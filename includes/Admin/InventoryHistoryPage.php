<?php

namespace NPS\Core\Admin;

if (!defined('ABSPATH')) exit;

final class InventoryHistoryPage
{
    private object $history;
    private array $config;
    private string $gameId = '';

    public function __construct(object $history, array $config)
    {
        $this->history = $history;
        $this->config = $config;
        add_action('admin_post_' . $this->actionName(), [$this, 'handleRollbackPost']);
        add_action('admin_post_' . $this->conditionActionName(), [$this,'handleConditionPost']);
    }

    public function bindGame(string $gameId): void
    {
        $this->gameId = $gameId;
    }

    private function conditionActionName(): string { return $this->actionName() . '_condition'; }

    private function conditionNonce(int $id,string $target,string $fingerprint): string
    {
        return $this->noncePrefix() . 'condition_' . $id . '_' . $target . '_' . $fingerprint;
    }

    public function render(): void
    {
        if (!current_user_can('manage_woocommerce')) return;

        $set_id = isset($_GET['setId']) ? trim(sanitize_text_field(wp_unslash((string)$_GET['setId']))) : '';
        $paged = isset($_GET['paged']) ? max(1, (int)$_GET['paged']) : 1;
        $per_page = isset($_GET['perPage']) ? (int)$_GET['perPage'] : 20;
        if (!in_array($per_page, [10, 20, 50, 100], true)) $per_page = 20;

        $offset = ($paged - 1) * $per_page;
        $transactions = $this->history->listTransactions($set_id, $per_page, $offset, 0);
        $total = $this->history->countTransactions($set_id);
        $total_pages = max(1, (int)ceil($total / $per_page));
        $sets = $this->history->listSetOptions();
        $noticeKey = $this->noticeKey();
        $noticeTypeKey = $this->noticeTypeKey();
        $notice = isset($_GET[$noticeKey]) ? sanitize_text_field(wp_unslash((string)$_GET[$noticeKey])) : '';
        $notice_type = isset($_GET[$noticeTypeKey]) ? sanitize_text_field(wp_unslash((string)$_GET[$noticeTypeKey])) : 'success';

        $conditionEnabled = $this->gameId !== '' && \NPS\Core\ConditionRuntime::enabled();
        $conditionAction = $this->conditionActionName();
        $conditionPlan = null;
        $conditionError = '';
        $conditionTx = 0;
        $conditionTarget = '';
        $conditionFingerprint = '';
        $conditionNonce = '';
        if ($conditionEnabled && isset($_GET['conditionTx'],$_GET['conditionTarget'])) {
            try {
                $conditionTx = is_scalar($_GET['conditionTx']) ? (int)$_GET['conditionTx'] : 0;
                $conditionTarget = is_string($_GET['conditionTarget']) ? wp_unslash($_GET['conditionTarget']) : '';
                if ($conditionTx <= 0) throw new \InvalidArgumentException('Ugyldig transaktion.');
                $conditionPlan = $this->history->previewConditionHistoryAction($this->gameId,$conditionTx,$conditionTarget);
                $conditionFingerprint = \NPS\Core\InventoryHistory::conditionHistoryFingerprint($conditionPlan);
                $conditionNonce = $this->conditionNonce($conditionTx,$conditionTarget,$conditionFingerprint);
            } catch (\Throwable $e) {
                $conditionError = $e->getMessage();
                $conditionPlan = null;
            }
        }

        $config = $this->config;
        include NPS_CORE_DIR . 'includes/Admin/Views/inventory-history-page.php';
    }

    public function handleConditionPost(): void
    {
        if (!current_user_can('manage_woocommerce') || $this->gameId === '') {
            wp_die('Ingen adgang.', '', ['response'=>403]);
        }
        if (!\NPS\Core\ConditionRuntime::enabled()) wp_die('Standregistrering er ikke aktiveret.', '', ['response'=>409]);
        $id = isset($_POST['transactionId']) && is_scalar($_POST['transactionId']) ? (int)$_POST['transactionId'] : 0;
        $target = isset($_POST['target']) && is_string($_POST['target']) ? wp_unslash($_POST['target']) : '';
        $fingerprint = isset($_POST['fingerprint']) && is_string($_POST['fingerprint']) ? wp_unslash($_POST['fingerprint']) : '';
        if ($id <= 0 || !preg_match('/^[a-f0-9]{64}$/D',$fingerprint) ||
            ($target !== 'reverse' && (\NPS\Core\Condition::normalize($target) !== $target || $target === \NPS\Core\Condition::DEFAULT))) {
            wp_die('Ugyldig standændring.', '', ['response'=>400]);
        }
        check_admin_referer($this->conditionNonce($id,$target,$fingerprint));
        try {
            $newId = $this->history->applyConditionHistoryAction($this->gameId,$id,$target,$fingerprint,
                isset($_POST['confirmLater']) && $_POST['confirmLater'] === '1');
            $ok = true;
            $message = 'Standhistorikken er gemt i transaktion #' . $newId . '.';
        } catch (\Throwable $e) {
            $ok = false;
            $message = $e->getMessage() . ' Genindlæs og kontrollér historikken før et nyt forsøg.';
        }
        $setId = isset($_POST['setId']) && is_string($_POST['setId']) ? sanitize_text_field(wp_unslash($_POST['setId'])) : '';
        $paged = isset($_POST['paged']) && is_scalar($_POST['paged']) ? max(1,(int)$_POST['paged']) : 1;
        $perPage = isset($_POST['perPage']) && is_scalar($_POST['perPage']) ? (int)$_POST['perPage'] : 20;
        if (!in_array($perPage,[10,20,50,100],true)) $perPage = 20;
        $url = add_query_arg([
            'setId'=>$setId,'paged'=>$paged,'perPage'=>$perPage,
            $this->noticeKey()=>$message,$this->noticeTypeKey()=>$ok?'success':'error',
        ],AdminHub::historyUrl($this->gameId));
        wp_safe_redirect($url);
        exit;
    }

    public function handleRollbackPost(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('No permission', 'No permission', ['response' => 403]);
        }

        $transaction_id = isset($_POST['transactionId']) ? (int)$_POST['transactionId'] : 0;
        if ($transaction_id <= 0) wp_die('Missing transactionId', 'Bad request', ['response' => 400]);

        check_admin_referer($this->noncePrefix() . $transaction_id);

        $set_id = isset($_POST['setId']) ? trim(sanitize_text_field(wp_unslash((string)$_POST['setId']))) : '';
        $paged = isset($_POST['paged']) ? max(1, (int)$_POST['paged']) : 1;
        $per_page = isset($_POST['perPage']) ? (int)$_POST['perPage'] : 20;
        if (!in_array($per_page, [10, 20, 50, 100], true)) $per_page = 20;

        try {
            $result = $this->history->rollbackTransaction($transaction_id);
            $ok = (bool)($result['ok'] ?? false);
            $message = (string)($result['message'] ?? ($ok ? 'Rollback udført.' : 'Rollback fejlede.'));
        } catch (\Throwable $e) {
            $ok = false;
            $message = 'Rollback fejlede: ' . $e->getMessage();
        }

        $historyBaseUrl = $this->config['history_base_url'] ?? null;
        $baseUrl = is_callable($historyBaseUrl)
            ? (string)$historyBaseUrl()
            : admin_url('edit.php?post_type=product&page=' . rawurlencode((string)$this->config['history_slug']));

        $url = add_query_arg([
            'setId' => $set_id,
            'paged' => $paged,
            'perPage' => $per_page,
            $this->noticeKey() => $message,
            $this->noticeTypeKey() => $ok ? 'success' : 'error',
        ], $baseUrl);

        wp_safe_redirect($url);
        exit;
    }

    private function actionName(): string { return (string)$this->config['rollback_action']; }
    private function noncePrefix(): string { return (string)$this->config['rollback_nonce_prefix']; }
    private function noticeKey(): string { return (string)$this->config['notice_key']; }
    private function noticeTypeKey(): string { return (string)$this->config['notice_type_key']; }
}
