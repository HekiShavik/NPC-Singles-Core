<?php
namespace NPS\Core\Admin;

use NPS\Core\PriceJobQueue;

if (!defined('ABSPATH')) exit;

final class PriceJobsPanel
{
    public static function boot(): void
    {
        add_action('wp_ajax_nps_price_jobs_overview', [self::class, 'ajax']);
        add_action('wp_ajax_nps_price_jobs_drive', [self::class, 'drive']);
    }

    public static function drive(): void
    {
        check_ajax_referer('nps_price_jobs', 'nonce');
        if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message'=>'Ingen adgang.'], 403);
        $providerId = sanitize_key((string)($_POST['provider_id'] ?? ''));
        wp_send_json_success(['attempted'=>PriceJobQueue::driveReady($providerId)]);
    }

    public static function ajax(): void
    {
        check_ajax_referer('nps_price_jobs', 'nonce');
        if (!current_user_can('manage_woocommerce')) wp_send_json_error(['message'=>'Ingen adgang.'], 403);
        $action = sanitize_key((string)($_POST['operation'] ?? ''));
        if ($action !== '') {
            $id = absint($_POST['job_id'] ?? 0);
            if (!$id || !PriceJobQueue::control($id, $action)) {
                wp_send_json_error(['message'=>'Jobbet har ændret status. Opdatér oversigten og prøv igen.'], 409);
            }
        }
        wp_send_json_success(['jobs'=>PriceJobQueue::overview(), 'available'=>PriceJobQueue::available()]);
    }

    public static function render(bool $compact = false): void
    {
        if (!current_user_can('manage_woocommerce')) return;
        $nonce = wp_create_nonce('nps_price_jobs');
        ?>
        <details id="nps-price-jobs" class="card" style="max-width:none;margin:12px 0;padding:12px 16px" open>
            <summary style="cursor:pointer;font-weight:600">Baggrundsopgaver – prisdata <span id="nps-price-job-count" class="description"></span></summary>
            <div id="nps-price-job-content" style="margin-top:8px">Henter jobstatus…</div>
            <p id="nps-price-job-note" class="description" aria-live="polite"></p>
        </details>
        <script>
        (() => {
            const panel = document.getElementById('nps-price-jobs');
            const content = document.getElementById('nps-price-job-content');
            const note = document.getElementById('nps-price-job-note');
            const count = document.getElementById('nps-price-job-count');
            const nonce = <?php echo wp_json_encode($nonce); ?>;
            const url = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
            const compact = <?php echo $compact ? 'true' : 'false'; ?>;
            let busy = false;
            let driving = false;
            let lastDriven = '';
            let pollTimer = null;
            let pollSoon = false;
            let fastUntil = 0;
            let lastJobs = [];
            const ACTIVE_POLL_MS = 2000;
            const IDLE_POLL_MS = 20000;
            let previousJobs = null;
            const labels = {pending:'I kø',running:'Kører',paused:'Pauset',waiting:'Afventer',failed:'Fejlet',completed:'Fuldført',cancelled:'Annulleret'};
            const terminal = s => s === 'completed' || s === 'cancelled';
            function el(tag, text) {
                const node = document.createElement(tag);
                if (text !== undefined) node.textContent = text;
                return node;
            }
            function notifyPriceChanges(jobs) {
                const next = new Map(jobs.map(job => [String(job.id), job]));
                if (previousJobs !== null) {
                    const changed = [];
                    for (const [id, job] of next) {
                        const old = previousJobs.get(id);
                        if (['completed','cancelled','failed','paused'].includes(job.status)
                            && (!old || old.status !== job.status || old.current !== job.current)) {
                            if (Number(job.current) > 0) changed.push(job);
                        }
                    }
                    // Recent history is bounded. An active job that disappears
                    // between polls may already have fallen out of that history.
                    for (const [id, job] of previousJobs) {
                        if (!terminal(job.status) && !next.has(id)) changed.push(job);
                    }
                    if (changed.length) document.dispatchEvent(new CustomEvent('nps-price-jobs-changed', {detail: changed}));
                }
                previousJobs = next;
            }
            function render(data) {
                const jobs = Array.isArray(data.jobs) ? data.jobs : [];
                const active = jobs.filter(j => !terminal(j.status));
                const recent = jobs.filter(j => terminal(j.status));
                count.textContent = active.length ? '(' + active.length + ' aktive/ventende)' : '';
                const fragment = document.createDocumentFragment();
                if (!data.available) fragment.append(el('p','Action Scheduler er ikke tilgængelig. Job kan ikke afvikles.'));
                if (!active.length) fragment.append(el('p','Ingen aktive prisjobs.'));
                const head = new Set();
                function actionButton(job, label, operation) {
                    const button = el('button',label);
                    button.type = 'button';
                    button.className = 'button button-small';
                    button.dataset.operation = operation;
                    button.dataset.job = String(job.id);
                    return button;
                }
                function renderCompactJobs(items, parent, showControls) {
                    const list = el('div'); list.className = 'nps-job-list';
                    for (const job of items) {
                        const item = el('div'); item.className = 'nps-job-item';
                        const provider = el('div',job.provider_name); provider.className = 'nps-job-provider';
                        const set = el('div',[job.game_name,job.set_name].filter(Boolean).join(' – ')); set.className = 'nps-job-set';
                        const state = el('div',labels[job.status] || job.status); state.className = 'nps-job-state';
                        const first = !head.has(job.provider_id);
                        if (showControls) head.add(job.provider_id);
                        if (showControls && first && ['paused','failed','waiting'].includes(job.status)) {
                            const sub = el('div','Blokerer næste job'); sub.className = 'description'; state.append(sub);
                        }
                        if (job.message) {
                            const msg = el('div',job.message); msg.className = 'description'; state.append(msg);
                        }
                        const progress = el('div'); progress.className = 'nps-job-progress';
                        const bar = el('progress'); bar.max = Math.max(1,Number(job.total)); bar.value = Number(job.current);
                        bar.setAttribute('aria-label','Behandlede kort');
                        progress.append(bar,el('div',job.current + ' / ' + job.total + ' kort behandlet'));
                        item.append(provider,set,state,progress);
                        if (showControls) {
                            const controls = el('div'); controls.className = 'nps-job-actions';
                            if (['paused','failed'].includes(job.status)) controls.append(actionButton(job,'Fortsæt','resume'));
                            else controls.append(actionButton(job,'Pause','pause'));
                            controls.append(actionButton(job,'Annuller','cancel'));
                            item.append(controls);
                        }
                        list.append(item);
                    }
                    parent.append(list);
                }
                function renderJobs(items, parent, showControls) {
                    if (compact) {
                        renderCompactJobs(items,parent,showControls);
                        return;
                    }
                    const table = el('table'); table.className = 'widefat striped';
                    const header = el('thead'); const tr = el('tr');
                    ['Prisudbyder','Spil / sæt','Status','Fremdrift','Handling'].forEach(label => tr.append(el('th',label)));
                    header.append(tr); table.append(header);
                    const body = el('tbody');
                    for (const job of items) {
                        const row = el('tr');
                        const first = !head.has(job.provider_id);
                        if (showControls) head.add(job.provider_id);
                        row.append(el('td',job.provider_name));
                        row.append(el('td',[job.game_name,job.set_name].filter(Boolean).join(' – ')));
                        const state = el('td',labels[job.status] || job.status);
                        if (showControls && first && ['paused','failed','waiting'].includes(job.status)) {
                            const sub = el('div','Blokerer næste job'); sub.className = 'description'; state.append(sub);
                        }
                        if (job.message) {
                            const msg = el('div',job.message); msg.className = 'description'; state.append(msg);
                        }
                        row.append(state);
                        const progress = el('td');
                        const bar = el('progress'); bar.max = Math.max(1,Number(job.total)); bar.value = Number(job.current);
                        bar.style.width = '100%'; bar.setAttribute('aria-label','Behandlede kort');
                        progress.append(bar,el('div',job.current + ' / ' + job.total + ' kort behandlet'));
                        row.append(progress);
                        const controls = el('td');
                        function button(label, operation) {
                            const btn = el('button',label); btn.type = 'button'; btn.className = 'button button-small';
                            btn.style.marginRight = '4px';
                            btn.dataset.operation = operation; btn.dataset.job = String(job.id);
                            return btn;
                        }
                        if (showControls) {
                            if (['paused','failed'].includes(job.status)) controls.append(button('Fortsæt','resume'));
                            else controls.append(button('Pause','pause'));
                            controls.append(button('Annuller','cancel'));
                        }
                        row.append(controls); body.append(row);
                    }
                    table.append(body); parent.append(table);
                }
                if (active.length) renderJobs(active, fragment, true);
                if (recent.length) {
                    const history = el('details'); history.style.marginTop = '8px';
                    history.open = !!content.querySelector('details[open]');
                    history.append(el('summary','Senest afsluttede jobs'));
                    renderJobs(recent, history, false); fragment.append(history);
                }
                content.replaceChildren(fragment);
                notifyPriceChanges(jobs);
            }
            function providerHeads(jobs) {
                const heads = new Map();
                for (const job of jobs) {
                    if (!terminal(job.status) && !heads.has(job.provider_id)) heads.set(job.provider_id, job);
                }
                return Array.from(heads.values());
            }
            function clearPoll() {
                if (pollTimer !== null) window.clearTimeout(pollTimer);
                pollTimer = null;
            }
            function schedulePoll(delay) {
                clearPoll();
                if (document.hidden) return;
                pollTimer = window.setTimeout(() => {
                    pollTimer = null;
                    refresh();
                }, delay);
            }
            function nextPollDelay() {
                const working = providerHeads(lastJobs).some(job => ['pending','running'].includes(job.status));
                return working || Date.now() < fastUntil ? ACTIVE_POLL_MS : IDLE_POLL_MS;
            }
            function wake(fast = false) {
                if (fast) fastUntil = Date.now() + IDLE_POLL_MS;
                if (document.hidden) return;
                if (busy) { pollSoon = true; return; }
                schedulePoll(0);
            }
            async function drive(jobs) {
                if (driving || document.hidden) return;
                const ready = providerHeads(jobs).filter(job => ['pending','running','waiting'].includes(job.status));
                if (!ready.length) return;
                const previous = ready.findIndex(job => job.provider_id === lastDriven);
                const provider = ready[(previous + 1) % ready.length].provider_id;
                lastDriven = provider;
                driving = true;
                try {
                    const params = new URLSearchParams({action:'nps_price_jobs_drive',nonce,provider_id:provider});
                    const response = await fetch(url,{method:'POST',credentials:'same-origin',body:params});
                    const json = await response.json();
                    if (!json.success) throw new Error('Prisjob kunne ikke startes.');
                } catch (error) {
                    console.warn('Singles: prisjob', error);
                } finally {
                    driving = false;
                }
            }
            async function refresh(operation = '', job = '') {
                if (busy) return;
                clearPoll();
                busy = true;
                try {
                    const params = new URLSearchParams({action:'nps_price_jobs_overview',nonce,operation,job_id:job});
                    const response = await fetch(url,{method:'POST',credentials:'same-origin',body:params});
                    const json = await response.json();
                    if (!json.success) throw new Error(json.data && json.data.message || 'Jobstatus kunne ikke hentes.');
                    const jobs = Array.isArray(json.data.jobs) ? json.data.jobs : [];
                    if (fastUntil && jobs.some(job => !lastJobs.some(old => old.id === job.id))) fastUntil = 0;
                    lastJobs = jobs;
                    render(json.data);
                    if (json.data.available) {
                        if (!operation) drive(lastJobs);
                        else if (operation === 'resume' || operation === 'cancel') pollSoon = true;
                    } else lastJobs = [];
                    note.textContent = 'Pause og annullering stopper efter den igangværende arbejdsenhed. Allerede hentede data beholdes.';
                } catch (error) { note.textContent = error.message || 'Kunne ikke opdatere jobstatus.'; }
                finally {
                    busy = false;
                    const delay = pollSoon ? 0 : nextPollDelay();
                    pollSoon = false;
                    schedulePoll(delay);
                }
            }
            panel.addEventListener('click', event => {
                const button = event.target.closest('button[data-operation]');
                if (!button || busy) return;
                const operation = button.dataset.operation;
                if (operation === 'cancel' && !window.confirm('Annuller jobbet? Allerede hentede data beholdes.')) return;
                refresh(operation,button.dataset.job);
            });
            // All five current game plugins use the same bulk-action ID suffixes.
            // Wake before the enqueue request, then poll quickly for a bounded
            // period so even a slow enqueue is noticed without changing the games.
            document.addEventListener('click', event => {
                const button = event.target.closest('button[id$="_bulk_apply"]');
                if (!button || button.disabled) return;
                const action = document.getElementById(button.id.replace(/_bulk_apply$/, '_bulk_action'));
                if (action && action.value === 'pricing_warm') wake(true);
            }, true);
            // Explicit notification for future integrations.
            document.addEventListener('nps-price-jobs-enqueued', () => wake(true));
            document.addEventListener('visibilitychange', () => {
                if (document.hidden) clearPoll();
                else wake();
            });
            wake();
        })();
        </script>
        <?php
    }
}
