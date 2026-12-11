<?php
// Run with WP-CLI against a fresh disposable local WooCommerce installation.
// Core is loaded after WP initialization to avoid unrelated application hooks.
require_once dirname(__DIR__, 2) . '/np-singles-core.php';

use NPS\Core\ConditionAttribute;
use NPS\Core\GameProvider;
use NPS\Core\Registry;
use NPS\Core\LegacyStockReference;
use NPS\Core\Migration\ConditionMigration\Preflight;
use NPS\Core\Migration\ConditionMigration\TestConverter;

final class FixtureGame implements GameProvider
{
    public function id(): string { return 'fixture'; }
    public function name(): string { return 'Fixture'; }
    public function slug(): string { return 'fixture'; }
    public function skuPrefix(): string { return 'FIX'; }
    public function metaKeys(): array { return []; }
    public function capabilities(): array { return []; }
    public function config(): array { return []; }
}
Registry::instance()->register(new FixtureGame());

function verify($actual, $expected, string $label): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function fixture(string $sku, int $qty, string $status, string $price, bool $sale = false): int
{
    $p = new WC_Product_Simple();
    $p->set_name('Fixture ' . $sku);
    $p->set_status($status);
    $p->set_sku($sku);
    $p->set_manage_stock(true);
    $p->set_stock_quantity($qty);
    $p->set_stock_status($qty ? 'instock' : 'outofstock');
    $p->set_regular_price($price);
    $p->set_weight('0.002');
    if ($sale) {
        $p->set_sale_price('20');
        $p->set_date_on_sale_from(time() - 3600);
        $p->set_date_on_sale_to(time() + 86400);
    }
    $attribute = new WC_Product_Attribute();
    $attribute->set_name('Fixture language');
    $attribute->set_options(['EN']);
    $attribute->set_visible(true);
    $p->set_attributes([$attribute]);
    $id = (int)$p->save();
    foreach (['game'=>'fixture','card_id'=>$sku,'set_id'=>'set','finish'=>'normal','language'=>'EN'] as $key=>$value) {
        update_post_meta($id, '_nps_' . $key, $value);
    }
    return $id;
}

function plan(int $id): array
{
    $r = Preflight::scan($id - 1, 1)['rows'][0] ?? [];
    verify($r['id'] ?? null, $id, 'fixture located');
    if (($r['status'] ?? '') !== 'candidate') throw new RuntimeException('Unexpected preflight: ' . json_encode($r));
    return $r['plan'];
}

verify(ConditionAttribute::provision()['ready'], true, 'registered condition terms');

// Real database lock contention, not just a PHP mutex. A second connection
// owns the shared lock and must prevent the callback from executing.
global $wpdb;
$other = new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
$lockName = \NPS\Core\InventoryWriteScope::lockName();
verify((string)$other->get_var($other->prepare('SELECT GET_LOCK(%s,0)',$lockName)),'1','other connection owns lock');
$entered = false;
try {
    \NPS\Core\InventoryWriteScope::run([],static function() use (&$entered) { $entered = true; },0);
    throw new LogicException('Expected lock contention');
} catch (RuntimeException $e) {
    verify($entered,false,'contended scope never invokes writer');
}
verify((string)$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)',$lockName)),'1','other lock released');
$nested = false;
\NPS\Core\InventoryWriteScope::run([],static function() use (&$nested): void {
    try {
        \NPS\Core\InventoryWriteScope::run([],static function() use (&$nested) { $nested = true; });
        throw new RuntimeException('Expected nested scope rejection');
    } catch (LogicException $e) {}
});
verify($nested,false,'nested scope cannot start transaction');
verify((string)$other->get_var($other->prepare('SELECT GET_LOCK(%s,0)',$lockName)),'1','scope releases on commit');
$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)',$lockName));
$badTable = $wpdb->prefix . 'nps_non_transactional_fixture';
$wpdb->query("CREATE TABLE {$badTable} (id INT) ENGINE=MyISAM");
try {
    \NPS\Core\InventoryWriteScope::run([$badTable],static function() use (&$entered) { $entered = true; });
    throw new LogicException('Expected nontransactional table rejection');
} catch (DomainException $e) {
    verify($entered,false,'nontransactional table blocks writer');
}
$wpdb->query("DROP TABLE {$badTable}");
verify((string)$other->get_var($other->prepare('SELECT GET_LOCK(%s,0)',$lockName)),'1','scope releases on table failure');
$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)',$lockName));
try {
    \NPS\Core\InventoryWriteScope::run([],static function(): void {
        update_option('nps_scope_fault_fixture','written');
        throw new RuntimeException('scope fixture failure');
    });
    throw new LogicException('Expected scope fault');
} catch (RuntimeException $e) {
    verify($e->getMessage(),'scope fixture failure','scope fault propagated');
}
wp_cache_flush();
verify(get_option('nps_scope_fault_fixture',false),false,'scope rolls back database write');
verify((string)$other->get_var($other->prepare('SELECT GET_LOCK(%s,0)',$lockName)),'1','scope releases on rollback');
$other->get_var($other->prepare('SELECT RELEASE_LOCK(%s)',$lockName));
$other->close();

$id = fixture('FIX-1', 8, 'publish', '25', true);
$before = wc_get_product($id);
$oldSlug = $before->get_slug();
$oldAttributes = $before->get_attributes('edit');
$oldWeight = $before->get_weight('edit');
$old = plan($id);
$child = TestConverter::convert($id, $old['fingerprint']);
$parent = wc_get_product($id);
$nm = wc_get_product($child);
verify($parent->get_slug(), $oldSlug, 'parent slug retained');
verify($parent->get_weight('edit'), $oldWeight, 'parent weight retained');
verify($parent->get_attributes('edit')['fixture-language']->get_options(), $oldAttributes['fixture-language']->get_options(), 'non-condition attribute retained');
verify(get_post_meta($id, '_nps_card_id', true), 'FIX-1', 'identity retained');
verify($nm->get_stock_managed_by_id(), $child, 'NM owns stock');
verify($nm->get_weight(), $oldWeight, 'inherited shipping weight');
verify($nm->get_price('edit'), '20', 'active sale price');
verify($parent->get_children(), [$child], 'exactly one variation');
verify($parent->get_stock_status(), 'instock', 'parent stock synchronized');
verify(LegacyStockReference::resolve($id)->get_id(), $child, 'legacy reference');

$zero = fixture('FIX-2', 0, 'draft', '');
$zeroChild = TestConverter::convert($zero, plan($zero)['fingerprint']);
verify(wc_get_product($zero)->get_status(), 'draft', 'draft stays draft');
verify(wc_get_product($zeroChild)->get_stock_quantity(), 0, 'unpriced zero-stock variant');
verify(wc_get_product($zeroChild)->get_price(), '', 'unpriced stays unpriced');

$bad = fixture('FIX-3', 4, 'publish', '12');
$badPlan = plan($bad);
try {
    TestConverter::convert($bad, $badPlan['fingerprint'], static function (): void {
        throw new RuntimeException('injected failure');
    });
    throw new LogicException('Expected injected failure');
} catch (RuntimeException $e) {
    verify($e->getMessage(), 'injected failure', 'expected rollback trigger');
}
$restored = wc_get_product($bad);
verify($restored->is_type('simple'), true, 'rollback restores type');
verify($restored->get_sku(), 'FIX-3', 'rollback restores SKU');
verify($restored->get_stock_quantity(), 4, 'rollback restores inventory');
verify(wc_get_product_id_by_sku('FIX-3'), $bad, 'rollback restores SKU lookup');
verify(get_post_meta($bad, LegacyStockReference::META_NM_VARIATION_ID, false), [], 'rollback removes marker');
verify(plan($bad)['fingerprint'], $badPlan['fingerprint'], 'rollback removes children and restores source');
$restored->set_stock_quantity(5);
$restored->save();
try {
    TestConverter::convert($bad, $badPlan['fingerprint']);
    throw new LogicException('Expected stale plan rejection');
} catch (DomainException $e) {
    verify($e->getMessage(), 'Produktet er ændret efter planlægning.', 'stale plan rejected');
}
verify(wc_get_product($bad)->get_stock_quantity(), 5, 'stale plan does not touch stock');
// Real historical stock preview against the actual game-style history tables.
$history = new \NPS\Core\InventoryHistory('fixture', 'fixture_inventory_history_version', [
    'card_id'=>'_nps_card_id', 'card_number'=>'_nps_card_number',
    'card_name'=>'_nps_card_name', 'finish'=>'_nps_finish',
    'language'=>'_nps_language', 'set_id'=>'_nps_set_id', 'set_name'=>'_nps_set_name',
]);
$historyId = fixture('FIX-4', 7, 'publish', '15');
update_post_meta($historyId, '_nps_set_name', 'Fixture set');
$history->recordStockChangeForProduct($historyId, 4, 7, 'fixture');
global $wpdb;
$txId = (int)$wpdb->get_var("SELECT MAX(id) FROM {$wpdb->prefix}fixture_inventory_transactions");
if (!$txId) throw new RuntimeException('Fixture history was not recorded.');
$nmId = TestConverter::convert($historyId, plan($historyId)['fingerprint']);
$preview = $history->previewConditionReclassification($txId, 'LP');
verify($preview['eligible'], true, 'historical preview is eligible');
verify($preview['quantity'], 3, 'only historical delta');
verify($preview['moves'][0]['source_after'], 4, 'earlier stock retained');
verify($preview['moves'][0]['target_id'], null, 'missing destination');
verify($preview['moves'][0]['target_after'], 3, 'new destination quantity');
verify($preview['requires_confirmation'], false, 'no observed subsequent history');
verify(wc_get_product($nmId)->get_stock_quantity(), 7, 'preview does not change NM');

$lp = \NPS\Core\ConditionVariationWriter::ensure($historyId, 'lp', 'FIX-4-LP');
$lp->set_stock_quantity(2);
$lp->save();
$preview = $history->previewConditionReclassification($txId, 'LP');
verify($preview['moves'][0]['target_id'], $lp->get_id(), 'reuse existing target in plan');
verify($preview['moves'][0]['target_after'], 5, 'existing target retained');
verify(wc_get_product($lp->get_id())->get_stock_quantity(), 2, 'preview does not change LP');
$nm = wc_get_product($nmId);
$nm->set_stock_quantity(6);
$nm->save();
verify($history->previewConditionReclassification($txId, 'LP')['requires_confirmation'], true, 'changed stock warns');
$nm->set_stock_quantity(2);
$nm->save();
verify($history->previewConditionReclassification($txId, 'LP')['eligible'], false, 'insufficient NM blocks');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}fixture_inventory_transactions"), 1, 'preview never creates transactions');
// Execute the correction with existing LP stock in the disposable DB.
$nm->set_stock_quantity(7);
$nm->save();
$approved = $history->previewConditionReclassification($txId, 'LP');
$txTable = $wpdb->prefix . 'fixture_inventory_transactions';
$lineTable = $wpdb->prefix . 'fixture_inventory_transaction_lines';
$originalTx = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$txTable} WHERE id=%d",$txId),ARRAY_A);
$originalLines = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$lineTable} WHERE transaction_id=%d ORDER BY id",$txId),ARRAY_A);
try {
    $history->applyConditionReclassificationForTest($txId,'LP',$approved,false,static function(): void {
        throw new RuntimeException('injected correction failure');
    });
    throw new LogicException('Expected injected correction failure');
} catch (RuntimeException $e) {
    verify($e->getMessage(),'injected correction failure','correction failure injection');
}
verify(wc_get_product($nmId)->get_stock_quantity(),7,'correction rollback restores NM');
verify(wc_get_product($lp->get_id())->get_stock_quantity(),2,'correction rollback restores LP');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}"),1,'correction rollback removes history');
$correctionId = $history->applyConditionReclassificationForTest($txId,'LP',$approved);
verify(wc_get_product($nmId)->get_stock_quantity(),4,'reclassification only moves historical quantity');
verify(wc_get_product($lp->get_id())->get_stock_quantity(),5,'LP stock retained and increased');
$correction = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$txTable} WHERE id=%d",$correctionId),ARRAY_A);
verify($correction['type'],'condition_change','correction type');
verify((int)$correction['rollback_of'],$txId,'correction link');
$correctionLines = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$lineTable} WHERE transaction_id=%d ORDER BY id",$correctionId),ARRAY_A);
verify(array_map(static fn($r)=>(int)$r['delta_qty'],$correctionLines),[-3,3],'balanced correction lines');
verify(array_map(static fn($r)=>(int)$r['product_id'],$correctionLines),[$nmId,$lp->get_id()],'stock-bearing IDs');
verify($history->rollbackTransaction($txId)['ok'],false,'sealed original rollback blocked');
try {
    $history->applyConditionReclassificationForTest($txId,'LP',$approved);
    throw new LogicException('Expected repeat rejection');
} catch (DomainException $e) {}
// Same-set registration must create a new normal transaction, not append to
// the sealed original; listing must not compact the sealed lines.
$additional = fixture('FIX-5',1,'publish','10');
$history->recordStockChangeForProduct($additional,0,1,'fixture');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}"),3,'new normal transaction after seal');
$history->listTransactions('',20,0,0);
verify($wpdb->get_row($wpdb->prepare("SELECT * FROM {$txTable} WHERE id=%d",$txId),ARRAY_A),$originalTx,'original transaction unchanged');
verify($wpdb->get_results($wpdb->prepare("SELECT * FROM {$lineTable} WHERE transaction_id=%d ORDER BY id",$txId),ARRAY_A),$originalLines,'original lines unchanged');

// Missing LP variant and stale confirmation.
$newTx = (int)$wpdb->get_var("SELECT MAX(id) FROM {$txTable}");
$newNm = TestConverter::convert($additional,plan($additional)['fingerprint']);
$newPreview = $history->previewConditionReclassification($newTx,'LP');
verify($newPreview['moves'][0]['target_id'],null,'missing target');
$newCorrection = $history->applyConditionReclassificationForTest($newTx,'LP',$newPreview,true);
$newLp = \NPS\Core\ConditionProducts::stockProduct($additional,'LP');
verify($newLp->get_sku(),'FIX-5-LP','experimental new SKU');
verify($newLp->get_stock_quantity(),1,'new LP stock');
verify($newLp->get_price('edit'),'','new LP remains unpriced');
verify(wc_get_product($newNm)->get_stock_quantity(),0,'NM exhausted without deleting parent');
// An inverse retains both original audit records and both variation IDs.
$reverse = $history->previewConditionReversal($correctionId);
verify(array_column($reverse['moves'],'after'),[2,7],'inverse restores previous LP and NM');
$lpEdited = wc_get_product($lp->get_id());
$lpEdited->set_stock_quantity(4);
$lpEdited->save();
try {
    $history->previewConditionReversal($correctionId);
    throw new LogicException('Expected changed stock rejection');
} catch (DomainException $e) {}
$lpEdited = wc_get_product($lp->get_id());
$lpEdited->set_stock_quantity(5);
$lpEdited->save();
verify($history->previewConditionReversal($correctionId),$reverse,'same observed quantities');
$beforeReverseCount = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}");
try {
    $history->reverseConditionReclassificationForTest($correctionId,$reverse,static function(): void {
        throw new RuntimeException('injected inverse failure');
    });
    throw new LogicException('Expected injected inverse failure');
} catch (RuntimeException $e) {
    verify($e->getMessage(),'injected inverse failure','inverse failure injection');
}
verify(wc_get_product($nmId)->get_stock_quantity(),4,'inverse rollback retains NM');
verify(wc_get_product($lp->get_id())->get_stock_quantity(),5,'inverse rollback retains LP');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}"),$beforeReverseCount,'inverse rollback removes history');
$inverse = $history->reverseConditionReclassificationForTest($correctionId,$reverse);
verify(wc_get_product($nmId)->get_stock_quantity(),7,'restored NM');
verify(wc_get_product($lp->get_id())->get_stock_quantity(),2,'restored preexisting LP');
$inverseTx = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$txTable} WHERE id=%d",$inverse),ARRAY_A);
verify($inverseTx['type'],'condition_reversal','inverse transaction type');
verify((int)$inverseTx['rollback_of'],$correctionId,'inverse linked to correction');
$inverseLines = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$lineTable} WHERE transaction_id=%d ORDER BY id",$inverse),ARRAY_A);
verify(array_map(static fn($r)=>(int)$r['delta_qty'],$inverseLines),[-3,3],'balanced inverse');
verify($wpdb->get_results($wpdb->prepare("SELECT * FROM {$lineTable} WHERE transaction_id=%d ORDER BY id",$correctionId),ARRAY_A),$correctionLines,'correction lines preserved');
verify($wpdb->get_row($wpdb->prepare("SELECT * FROM {$txTable} WHERE id=%d",$txId),ARRAY_A),$originalTx,'original transaction still unchanged');
verify($wpdb->get_results($wpdb->prepare("SELECT * FROM {$lineTable} WHERE transaction_id=%d ORDER BY id",$txId),ARRAY_A),$originalLines,'original lines still unchanged');
try {
    $history->reverseConditionReclassificationForTest($correctionId,$reverse);
    throw new LogicException('Expected repeat reversal rejection');
} catch (DomainException $e) {}
try {
    $history->previewConditionReclassification($txId,'LP');
    throw new LogicException('Expected sealed original rejection after reversal');
} catch (DomainException $e) {}
verify($history->rollbackTransaction($txId)['ok'],false,'original stays sealed after reversal');

// Explicitly recorded subsequent history blocks automatic inversion, even
// with unchanged current quantities. Use the existing history writer's
// recordCreatedProduct for a synthetic later transaction on the second card.
$secondReverse = $history->previewConditionReversal($newCorrection);
verify(count($secondReverse['moves']),2,'second correction reversible initially');
$history->recordCreatedProduct('later-set',['name'=>'Later fixture'],$additional,'FIX-5','5','Fixture','normal','EN',0,1,'fixture');
try {
    $history->previewConditionReversal($newCorrection);
    throw new LogicException('Expected later history rejection');
} catch (DomainException $e) {
    verify($e->getMessage(),'Der er senere lagerhistorik på varen. Automatisk fortrydelse er blokeret.','later history conflict');
}
verify(wc_get_product($newLp->get_id())->get_stock_quantity(),1,'blocked reversal retains LP stock');
// UI read contract: the parent remains the identity, and only explicit
// condition entries carry stock-bearing variant IDs.
$index = new \NPS\Core\ProductIndex('_nps_card_id', '_nps_finish', '_nps_language');
$legacyId = fixture('FIX-INDEX', 6, 'publish', '11');
$legacy = $index->existingByCardIds(['FIX-INDEX'],'EN')['existing']['FIX-INDEX|normal|EN'];
verify($legacy['post_id'],$legacyId,'legacy identity');
verify($legacy['stock'],6,'legacy scalar stock');
verify($legacy['price'],11.0,'legacy scalar price');
verify($legacy['product_type'],'simple','simple read type');
verify($legacy['legacy_editable'],true,'simple legacy editing');
verify($legacy['conditions']['nm']['post_id'],$legacyId,'legacy NM reference');
verify($legacy['total_stock'],6,'legacy total');
$indexed = $index->existingByCardIds(['FIX-4','FIX-5'],'EN')['existing'];
$variable = $indexed['FIX-4|normal|EN'];
verify($variable['post_id'],$historyId,'variable identity remains parent');
verify($variable['product_type'],'variable','variable read type');
verify($variable['legacy_editable'],false,'no old scalar writes on variable');
verify($variable['stock'],null,'no legacy scalar stock');
verify($variable['price'],null,'no legacy scalar price');
verify($variable['conditions']['nm']['post_id'],$nmId,'NM variant reference');
verify($variable['conditions']['nm']['stock'],7,'NM stock after reversal');
verify($variable['conditions']['lp']['stock'],2,'LP stock after reversal');
verify($variable['conditions']['nm']['price'],15.0,'NM regular price');
verify($variable['conditions']['lp']['price'],null,'LP not silently priced as NM');
verify($variable['total_stock'],9,'aggregate is read only');
verify(array_keys($variable['conditions']),['nm','lp'],'canonical condition order');
$second = $indexed['FIX-5|normal|EN'];
verify($second['conditions']['nm']['stock'],0,'zero stock variant included');
verify($second['conditions']['lp']['stock'],1,'second LP stock');
verify($second['total_stock'],1,'second total');
// New inventory registration must keep two conditions of the same
// finish in independent history lines and not append to legacy history.
$changes = [
    ['parent_id'=>$historyId,'variation_id'=>$nmId,'condition'=>'nm','before'=>7,'after'=>9],
    ['parent_id'=>$historyId,'variation_id'=>$lp->get_id(),'condition'=>'lp','before'=>2,'after'=>5],
];
$countBefore = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}");
try {
    $history->applyConditionInventoryForTest($changes,static function(): void {
        throw new RuntimeException('injected variant registration failure');
    });
    throw new LogicException('Expected registration failure');
} catch (RuntimeException $e) {
    verify($e->getMessage(),'injected variant registration failure','registration failure injection');
}
verify(wc_get_product($nmId)->get_stock_quantity(),7,'rollback restores NM');
verify(wc_get_product($lp->get_id())->get_stock_quantity(),2,'rollback preserves LP');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}"),$countBefore,'registration rollback removes transaction');
$wrong = $changes;
$wrong[1]['condition'] = 'gd'; // Mismatched variant ID, not a duplicate stand request.
try {
    $history->applyConditionInventoryForTest($wrong);
    throw new LogicException('Expected condition mismatch rejection');
} catch (DomainException $e) {}
verify(wc_get_product($nmId)->get_stock_quantity(),7,'mismatch rejects entire batch');
$inventoryId = $history->applyConditionInventoryForTest($changes);
verify(wc_get_product($nmId)->get_stock_quantity(),9,'registered NM stock');
verify(wc_get_product($lp->get_id())->get_stock_quantity(),5,'registered LP stock');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}"),$countBefore+1,'separate batch transaction');
$listed = array_values(array_filter($history->listTransactions('',100,0,0),static fn($r)=>$r['id']===$inventoryId))[0];
verify($listed['type'],'normal','one normal inventory type');
verify($listed['delta_total'],5,'batch net quantity');
verify(array_column($listed['lines'],'condition'),['nm','lp'],'distinct stored conditions');
verify(array_column($listed['lines'],'product_id'),[$nmId,$lp->get_id()],'explicit variation IDs');
verify(array_column($listed['lines'],'parent_id'),[$historyId,$historyId],'shared parent identity');
try {
    $history->applyConditionInventoryForTest($changes);
    throw new LogicException('Expected stale quantity rejection');
} catch (DomainException $e) {}
verify(wc_get_product($nmId)->get_stock_quantity(),9,'stale batch cannot add twice');
$more = [['parent_id'=>$historyId,'variation_id'=>$lp->get_id(),'condition'=>'lp','before'=>5,'after'=>6]];
verify($history->applyConditionInventoryForTest($more),$inventoryId,'same-set and language normal transaction reused');
$allHistory = $history->listTransactions('',100,0,0);
$listed = array_values(array_filter($allHistory,static fn($r)=>$r['id']===$inventoryId))[0];
verify(count($listed['lines']),2,'normal compaction merges only same stock reference');
verify(array_column($listed['lines'],'condition'),['nm','lp'],'compaction preserves stand');
verify(array_column($listed['lines'],'qty_after'),[9,6],'compaction retains final quantities');
$legacyListed = array_values(array_filter($allHistory,static fn($r)=>$r['id']===$txId))[0];
verify($legacyListed['lines'][0]['condition'],'nm','historical transaction reads as NM');
verify($legacyListed['lines'][0]['parent_id'],$historyId,'historical parent reference');
verify($history->previewConditionReclassification($inventoryId,'LP')['eligible'],false,'mixed NM/LP transaction not silently reclassified');
// Explicit NM history can use the exact same reclassification preview.
$explicitId = fixture('FIX-EXPLICIT',1,'publish','10');
update_post_meta($explicitId,'_nps_set_id','explicit-set');
$explicitNm = TestConverter::convert($explicitId,plan($explicitId)['fingerprint']);
$explicitTx = $history->applyConditionInventoryForTest([
    ['parent_id'=>$explicitId,'variation_id'=>$explicitNm,'condition'=>'nm','before'=>1,'after'=>4],
]);
$explicitPreview = $history->previewConditionReclassification($explicitTx,'LP');
verify($explicitPreview['eligible'],true,'explicit NM history reclassification');
verify($explicitPreview['quantity'],3,'explicit NM historical delta');
verify($explicitPreview['moves'][0]['parent_id'],$explicitId,'explicit NM parent identity');
verify(\NPS\Core\HistoryStockReference::resolve(['product_id'=>$explicitNm,'meta_json'=>json_encode(['condition'=>'nm','parent_id'=>$explicitId])])->get_id(),$explicitNm,'common reference resolves explicit stock');

verify($wpdb->get_results($wpdb->prepare("SELECT * FROM {$lineTable} WHERE transaction_id=%d ORDER BY id",$txId),ARRAY_A),$originalLines,'legacy lines unchanged by new registration');
// Unified rollback reads both old and explicit references. The existing
// NM and LP registration belongs to one ordinary transaction.
$rollbackPlan = $history->previewInventoryRollback($inventoryId);
verify($rollbackPlan['eligible'],true,'mixed condition inventory rollback eligible');
verify(array_column($rollbackPlan['moves'],'condition'),['nm','lp'],'mixed conditions preserved');
verify(array_column($rollbackPlan['moves'],'qty_before'),[7,2],'restore both original quantities');
$beforeCount = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}");
$failed = $history->rollbackTransaction($inventoryId,static function(): void {
    throw new RuntimeException('injected inventory rollback failure');
});
verify($failed['ok'],false,'injected rollback fails');
verify($failed['message'],'injected inventory rollback failure','expected fault');
verify(wc_get_product($nmId)->get_stock_quantity(),9,'failed rollback restores NM');
verify(wc_get_product($lp->get_id())->get_stock_quantity(),6,'failed rollback preserves LP');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}"),$beforeCount,'failed rollback removes history');
$success = $history->rollbackTransaction($inventoryId);
verify($success['ok'],true,'mixed stand rollback');
verify(wc_get_product($nmId)->get_stock_quantity(),7,'rollback restores NM');
verify(wc_get_product($lp->get_id())->get_stock_quantity(),2,'rollback restores LP');
verify($history->rollbackTransaction($inventoryId)['ok'],false,'duplicate rollback rejected');
$rollbackRows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$lineTable} WHERE transaction_id=%d ORDER BY id",$success['rollback_transaction_id']),ARRAY_A);
verify(array_map(static fn($r)=>(int)$r['delta_qty'],$rollbackRows),[-2,-4],'ordinary inverse quantities');
verify(array_map(static fn($r)=>json_decode($r['meta_json'],true)['condition'],$rollbackRows),['nm','lp'],'inverse stands');

// A migrated created-product line must restore only NM stock, preserving
// the parent and all other stands. No special transaction type.
$created = fixture('FIX-ROLLBACK-CREATED',3,'publish','10');
update_post_meta($created,'_nps_set_id','rollback-created-set');
$history->recordCreatedProduct('rollback-created-set',['name'=>'Fixture'],$created,'FIX-ROLLBACK-CREATED','1','Fixture','normal','EN',0,3,'fixture');
$createdTx = (int)$wpdb->get_var("SELECT MAX(id) FROM {$txTable}");
$createdNm = TestConverter::convert($created,plan($created)['fingerprint']);
$createdLp = \NPS\Core\ConditionVariationWriter::ensure($created,'lp','FIX-ROLLBACK-CREATED-LP');
$createdLp->set_stock_quantity(2);
$createdLp->set_stock_status('instock');
$createdLp->save();
$createdPlan = $history->previewInventoryRollback($createdTx);
verify($createdPlan['eligible'],true,'legacy created history resolves');
verify($createdPlan['moves'][0]['product_id'],$createdNm,'old ID resolves NM');
verify($createdPlan['moves'][0]['delete_product'],false,'migrated parent must not be deleted');
verify($history->rollbackTransaction($createdTx)['ok'],true,'legacy created rollback');
verify(wc_get_product($createdNm)->get_stock_quantity(),0,'created NM stock removed');
verify(wc_get_product($createdLp->get_id())->get_stock_quantity(),2,'unrelated LP retained');
verify(wc_get_product($created)->is_type('variable'),true,'parent retained');

// Existing simple created-product behavior remains available before migration.
$simpleCreated = fixture('FIX-SIMPLE-ROLLBACK',2,'draft','10');
update_post_meta($simpleCreated,'_nps_set_id','simple-rollback-set');
$history->recordCreatedProduct('simple-rollback-set',['name'=>'Fixture'],$simpleCreated,'FIX-SIMPLE-ROLLBACK','1','Fixture','normal','EN',0,2,'fixture');
$simpleTx = (int)$wpdb->get_var("SELECT MAX(id) FROM {$txTable}");
verify($history->rollbackTransaction($simpleTx)['ok'],true,'simple created rollback');
verify((bool)wc_get_product($simpleCreated),false,'simple product removed as before');

// Daily inventory entry can add a missing stand, without converting
// the parent again or copying an NM price. Variant creation and history
// are included in the same disposable transaction.
$missingParent = fixture('FIX-NEW-STAND',4,'publish','19');
update_post_meta($missingParent,'_nps_set_id','new-stand-set');
$missingNm = TestConverter::convert($missingParent,plan($missingParent)['fingerprint']);
$missingChanges = [
    ['parent_id'=>$missingParent,'variation_id'=>null,'condition'=>'lp','before'=>0,'after'=>3],
    ['parent_id'=>$missingParent,'variation_id'=>null,'condition'=>'gd','before'=>0,'after'=>2],
];
$beforeMissingCount = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}");
try {
    $history->applyConditionInventoryForTest($missingChanges,static function(): void {
        throw new RuntimeException('injected new stand failure');
    });
    throw new LogicException('Expected new stand registration failure');
} catch (RuntimeException $e) {
    verify($e->getMessage(),'injected new stand failure','new stand fault');
}
verify(\NPS\Core\ConditionProducts::stockProduct($missingParent,'lp'),null,'failed creation leaves no LP');
verify(wc_get_product_id_by_sku('FIX-NEW-STAND-LP'),0,'failed creation restores SKU lookup');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}"),$beforeMissingCount,'failed creation removes history');
verify(count(wc_get_product($missingParent)->get_attributes()['pa_condition']->get_options()),1,'failed creation restores parent options');

$duplicate = [$missingChanges[0],$missingChanges[0]];
try {
    $history->applyConditionInventoryForTest($duplicate);
    throw new LogicException('Expected duplicate missing stand rejection');
} catch (InvalidArgumentException $e) {}
verify(\NPS\Core\ConditionProducts::stockProduct($missingParent,'lp'),null,'duplicate request makes no variant');
$collisionId = fixture('FIX-NEW-STAND-GD',0,'draft','10');
try {
    $history->applyConditionInventoryForTest($missingChanges);
    throw new LogicException('Expected SKU conflict');
} catch (DomainException $e) {}
verify(\NPS\Core\ConditionProducts::stockProduct($missingParent,'lp'),null,'SKU collision rejects whole batch');
wp_delete_post($collisionId,true);
$missingTx = $history->applyConditionInventoryForTest($missingChanges);
$missingLp = \NPS\Core\ConditionProducts::stockProduct($missingParent,'lp');
$missingGd = \NPS\Core\ConditionProducts::stockProduct($missingParent,'gd');
verify($missingLp->get_sku('edit'),'FIX-NEW-STAND-LP','LP SKU uses common convention');
verify($missingGd->get_sku('edit'),'FIX-NEW-STAND-GD','GD SKU uses common convention');
verify($missingLp->get_stock_quantity('edit'),3,'new LP stock');
verify($missingGd->get_stock_quantity('edit'),2,'new GD stock');
verify($missingLp->get_regular_price('edit'),'','LP not priced from NM');
verify(wc_get_product($missingNm)->get_stock_quantity('edit'),4,'NM unchanged');
verify(wc_get_product($missingNm)->get_regular_price('edit'),'19','NM price unchanged');
$registered = array_values(array_filter($history->listTransactions('',100,0,0),static fn($r)=>$r['id']===$missingTx))[0];
verify($registered['type'],'normal','new variants use normal history');
verify(array_column($registered['lines'],'condition'),['lp','gd'],'new stands recorded');
verify(array_column($registered['lines'],'product_id'),[$missingLp->get_id(),$missingGd->get_id()],'new actual stock IDs recorded');
try {
    $history->applyConditionInventoryForTest($missingChanges);
    throw new LogicException('Expected stale absence rejection');
} catch (DomainException $e) {}
verify(wc_get_product($missingLp->get_id())->get_stock_quantity('edit'),3,'stale creation cannot add twice');
verify($history->rollbackTransaction($missingTx)['ok'],true,'new stand batch uses ordinary rollback');
verify(wc_get_product($missingLp->get_id())->get_stock_quantity('edit'),0,'rollback empties new LP');
verify(wc_get_product($missingGd->get_id())->get_stock_quantity('edit'),0,'rollback empties new GD');
verify(wc_get_product($missingNm)->get_stock_quantity('edit'),4,'rollback preserves NM');

// Use the shared import service with a builder fixture which creates the
// same empty simple draft contract as the game-specific builders.
$builder = new class {
    public function create_draft_product_from_card_snapshot(array $snap,string $finish,string $lang,array $setInfo): array {
        $p = new WC_Product_Simple();
        $p->set_name($snap['name']);
        $p->set_status('draft');
        $attribute = new WC_Product_Attribute();
        $attribute->set_name('Fixture language');
        $attribute->set_options([$lang]);
        $p->set_attributes([$attribute]);
        $id = (int)$p->save();
        foreach (['game'=>'fixture','card_id'=>$snap['id'],'set_id'=>$setInfo['id'],'finish'=>$finish,'language'=>$lang] as $k=>$v) {
            update_post_meta($id,'_nps_'.$k,$v);
        }
        return ['ok'=>true,'post_id'=>$id];
    }
};
$import = new \NPS\Core\ProductImportService($builder,$index,$history,['game_id'=>'fixture']);
$job = ['cardId'=>'NEW-LP','lang'=>'EN','finish'=>'normal','condition'=>'lp','qty'=>3,'price'=>'12.50'];
$snap = ['id'=>'NEW-LP','name'=>'New LP fixture','number'=>'9'];
$set = ['id'=>'new-product-set','name'=>'New set','ptcgoCode'=>'NEW'];
$beforeNew = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}");
try {
    $import->createConditionProductForTest($set['id'],$set,$snap,$job,static function(): void {
        throw new RuntimeException('injected new product failure');
    });
    throw new LogicException('Expected new product failure');
} catch (RuntimeException $e) {
    verify($e->getMessage(),'injected new product failure','new product fault');
}
verify($index->existingByCardIds(['NEW-LP'],'EN')['existing'],[],'failed creation leaves no parent');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}"),$beforeNew,'failed creation leaves no history');
$createdNew = $import->createConditionProductForTest($set['id'],$set,$snap,$job);
$createdNewParent = $createdNew['post_id'];
$createdNewLp = $createdNew['variation_id'];
verify($createdNew['sku'],'EN-NEW-009-NORMAL-LP','existing SKU policy and condition');
verify(array_keys(\NPS\Core\ConditionProducts::stockProducts($createdNewParent)),['lp'],'only requested condition created');
verify(wc_get_product($createdNewLp)->get_stock_quantity(),3,'initial LP quantity');
verify((float)wc_get_product($createdNewLp)->get_regular_price(),12.5,'staged price saved');
verify(get_post_meta($createdNewParent,\NPS\Core\ConditionVariationWriter::BASE_SKU_META,true),'EN-NEW-009-NORMAL','base SKU independent of existing conditions');
verify(get_post_meta($createdNewParent,LegacyStockReference::META_NM_VARIATION_ID,false),[],'no legacy migration marker for new product');
$listedNew = array_values(array_filter($history->listTransactions('',100,0,0),static fn($r)=>$r['id']===$createdNew['transaction_id']))[0];
verify($listedNew['lines'][0]['condition'],'lp','first creation records LP');
verify($listedNew['lines'][0]['product_id'],$createdNewLp,'first creation references stock-bearing variant');
try {
    $import->createConditionProductForTest($set['id'],$set,$snap,$job);
    throw new LogicException('Expected duplicate product rejection');
} catch (DomainException $e) {}
verify($history->applyConditionInventoryForTest([
    ['parent_id'=>$createdNewParent,'variation_id'=>null,'condition'=>'nm','before'=>0,'after'=>2],
]),$createdNew['transaction_id'],'NM can be added later to same normal transaction');
$newNm = \NPS\Core\ConditionProducts::stockProduct($createdNewParent,'nm');
verify($newNm->get_sku('edit'),'EN-NEW-009-NORMAL','later NM receives base SKU');
verify($newNm->get_stock_quantity(),2,'later NM stock');
verify($history->rollbackTransaction($createdNew['transaction_id'])['ok'],true,'new product rollback uses common path');
verify(wc_get_product($createdNewLp)->get_stock_quantity(),0,'rollback initial LP');
verify(wc_get_product($newNm->get_id())->get_stock_quantity(),0,'rollback later NM');
verify(wc_get_product($createdNewParent)->is_type('variable'),true,'new parent retained');

// Price and quantity are independent fields of the same stand. Price
// changes alone do not create or append to inventory history.
$priceCount = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}");
$priceLineCount = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$lineTable}");
$priceChange = ['parent_id'=>$createdNewParent,'variation_id'=>$createdNewLp,'condition'=>'lp',
    'before'=>0,'after'=>0,'price_before'=>'12.50','price_after'=>'0'];
verify($history->applyConditionInventoryForTest([$priceChange]),0,'price-only request has no inventory transaction');
verify(wc_get_product($createdNewLp)->get_regular_price('edit'),'0','zero price saved');
verify(wc_get_product($createdNewLp)->get_price('edit'),'0','zero active price');
verify(wc_get_product($newNm->get_id())->get_regular_price('edit'),'','other stand unchanged');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$txTable}"),$priceCount,'price-only creates no transaction');
verify((int)$wpdb->get_var("SELECT COUNT(*) FROM {$lineTable}"),$priceLineCount,'price-only creates no lines');
try {
    $history->applyConditionInventoryForTest([$priceChange]);
    throw new LogicException('Expected stale price rejection');
} catch (DomainException $e) {}
$combined = array_replace($priceChange,['after'=>5,'price_before'=>'0','price_after'=>'8.25']);
try {
    $history->applyConditionInventoryForTest([$combined],static function(): void {
        throw new RuntimeException('injected price and stock failure');
    });
    throw new LogicException('Expected combined fault');
} catch (RuntimeException $e) {
    verify($e->getMessage(),'injected price and stock failure','combined fault');
}
verify(wc_get_product($createdNewLp)->get_stock_quantity(),0,'combined failure restores stock');
verify(wc_get_product($createdNewLp)->get_regular_price('edit'),'0','combined failure restores price');
$combinedTx = $history->applyConditionInventoryForTest([$combined]);
verify($combinedTx>0,true,'combined creates stock transaction');
verify(wc_get_product($createdNewLp)->get_stock_quantity(),5,'combined stock saved');
verify(wc_get_product($createdNewLp)->get_regular_price('edit'),'8.25','combined price saved');
$clear = array_replace($priceChange,['before'=>5,'after'=>5,'price_before'=>'8.25','price_after'=>'']);
verify($history->applyConditionInventoryForTest([$clear]),0,'clear price has no stock transaction');
verify(wc_get_product($createdNewLp)->get_regular_price('edit'),'','clear regular price');
verify(wc_get_product($createdNewLp)->get_price('edit'),'','clear active price');
verify(wc_get_product($createdNewLp)->get_stock_quantity(),5,'clear price retains stock');
verify($history->rollbackTransaction($combinedTx)['ok'],true,'stock rollback remains available');
verify(wc_get_product($createdNewLp)->get_stock_quantity(),0,'stock rollback restores quantity');
verify(wc_get_product($createdNewLp)->get_regular_price('edit'),'','stock rollback does not revert price');

// Price of an as-yet absent stand can be staged together with its first
// stock change. No price-only creation of an empty stand.
$withPrice = ['parent_id'=>$createdNewParent,'variation_id'=>null,'condition'=>'po',
    'before'=>0,'after'=>2,'price_before'=>'','price_after'=>'2.50'];
$history->applyConditionInventoryForTest([$withPrice]);
$newPo = \NPS\Core\ConditionProducts::stockProduct($createdNewParent,'po');
verify($newPo->get_stock_quantity(),2,'new PO quantity');
verify((float)$newPo->get_regular_price('edit'),2.5,'new PO staged price');

// Existing sale price and dates are not silently removed or invalidated.
$saleVariant = wc_get_product($child);
$saleFrom = $saleVariant->get_date_on_sale_from('edit')->getTimestamp();
$saleTo = $saleVariant->get_date_on_sale_to('edit')->getTimestamp();
$saleRequest = ['parent_id'=>$id,'variation_id'=>$child,'condition'=>'nm',
    'before'=>8,'after'=>8,'price_before'=>'25','price_after'=>'19'];
try {
    $history->applyConditionInventoryForTest([$saleRequest]);
    throw new LogicException('Expected incompatible sale rejection');
} catch (DomainException $e) {}
verify($history->applyConditionInventoryForTest([array_replace($saleRequest,['price_after'=>'30'])]),0,'valid regular price with sale');
$saleVariant = wc_get_product($child);
verify($saleVariant->get_regular_price('edit'),'30','sale regular price updated');
verify($saleVariant->get_price('edit'),'20','sale remains active');
verify($saleVariant->get_date_on_sale_from('edit')->getTimestamp(),$saleFrom,'sale start retained');
verify($saleVariant->get_date_on_sale_to('edit')->getTimestamp(),$saleTo,'sale end retained');

// Actual admin service path, with normal WordPress capability checks,
// no test fault injection and targeted cache invalidation.
\NPS\Core\SetStatus::install();
$adminChange = ['parent_id'=>$createdNewParent,'variation_id'=>$createdNewLp,'condition'=>'lp',
    'before'=>0,'after'=>1,'price_before'=>'','price_after'=>'7.50'];
try {
    $history->applyConditionInventory('fixture',[$adminChange]);
    throw new RuntimeException('Expected deployment gate');
} catch (LogicException $e) {
    verify($e->getMessage(),'Standregistrering er endnu ikke aktiveret.','disabled by default');
}
define('NPS_CONDITION_ADMIN_WRITES',true);
wp_set_current_user(0);
try {
    $history->applyConditionInventory('fixture',[$adminChange]);
    throw new RuntimeException('Expected capability rejection');
} catch (DomainException $e) {}
$adminUser = get_user_by('login','testadmin');
verify((bool)$adminUser,true,'test admin available');
wp_set_current_user($adminUser->ID);
try {
    $history->applyConditionInventory('unknown',[$adminChange]);
    throw new RuntimeException('Expected game rejection');
} catch (DomainException $e) {}
$adminTx = $history->applyConditionInventory('fixture',[$adminChange]);
verify($adminTx>0,true,'admin path records normal stock history');
verify(wc_get_product($createdNewLp)->get_stock_quantity(),1,'admin stock persisted');
verify((float)wc_get_product($createdNewLp)->get_regular_price('edit'),7.5,'admin price persisted');
try {
    $history->applyConditionInventory('fixture',[$adminChange]);
    throw new RuntimeException('Expected stale admin write rejection');
} catch (DomainException $e) {}
verify(wc_get_product($createdNewLp)->get_stock_quantity(),1,'stale admin write leaves stock unchanged');
wp_set_current_user(0);

// Authenticated history action: plan approval, real reservation check,
// permission validation and one shared correction/reversal implementation.
$adminHistoryParent = fixture('FIX-ADMIN-HISTORY',5,'publish','10');
update_post_meta($adminHistoryParent,'_nps_set_id','admin-history-set');
wp_set_current_user($adminUser->ID);
$history->recordStockChangeForProduct($adminHistoryParent,2,5,'fixture');
$adminHistoryTx = (int)$wpdb->get_var("SELECT MAX(id) FROM {$txTable}");
$adminHistoryNm = TestConverter::convert($adminHistoryParent,plan($adminHistoryParent)['fingerprint']);
$adminPreview = $history->previewConditionHistoryAction('fixture',$adminHistoryTx,'lp');
verify($adminPreview['eligible'],true,'admin reclassification preview');
verify($adminPreview['quantity'],3,'only recorded cards moved');
$fingerprint = \NPS\Core\InventoryHistory::conditionHistoryFingerprint($adminPreview);
wp_set_current_user(0);
try {
    $history->applyConditionHistoryAction('fixture',$adminHistoryTx,'lp',$fingerprint,true);
    throw new RuntimeException('Expected permission rejection');
} catch (DomainException $e) {}
wp_set_current_user($adminUser->ID);
try {
    $history->applyConditionHistoryAction('unknown',$adminHistoryTx,'lp',$fingerprint,true);
    throw new RuntimeException('Expected game rejection');
} catch (DomainException $e) {}
try {
    $history->applyConditionHistoryAction('fixture',$adminHistoryTx,'lp',str_repeat('0',64),true);
    throw new RuntimeException('Expected stale fingerprint rejection');
} catch (DomainException $e) {}
$wpdb->insert($wpdb->prefix . 'wc_reserved_stock',[
    'order_id'=>999999,'product_id'=>$adminHistoryNm,'stock_quantity'=>1,
    'timestamp'=>gmdate('Y-m-d H:i:s',time()-60),'expires'=>gmdate('Y-m-d H:i:s',time()+3600),
]);
verify((bool)\NPS\Core\StockReservations::forProducts([$adminHistoryNm]),true,'reservation fixture active');
try {
    $history->applyConditionHistoryAction('fixture',$adminHistoryTx,'lp',$fingerprint,true);
    throw new RuntimeException('Expected reservation rejection');
} catch (DomainException $e) {
    verify($e->getMessage(),'Der er aktive lagerreservationer på varen.','live reservation blocks correction');
}
verify(wc_get_product($adminHistoryNm)->get_stock_quantity(),5,'reservation rejection preserves NM');
$wpdb->delete($wpdb->prefix . 'wc_reserved_stock',['order_id'=>999999,'product_id'=>$adminHistoryNm]);
$adminCorrection = $history->applyConditionHistoryAction('fixture',$adminHistoryTx,'lp',$fingerprint,true);
$adminHistoryLp = \NPS\Core\ConditionProducts::stockProduct($adminHistoryParent,'lp');
verify(wc_get_product($adminHistoryNm)->get_stock_quantity(),2,'admin correction NM');
verify($adminHistoryLp->get_stock_quantity(),3,'admin correction LP');
try {
    $history->applyConditionHistoryAction('fixture',$adminHistoryTx,'lp',$fingerprint,true);
    throw new RuntimeException('Expected duplicate correction rejection');
} catch (DomainException $e) {}
$adminReversePreview = $history->previewConditionHistoryAction('fixture',$adminCorrection,'reverse');
$adminReverse = $history->applyConditionHistoryAction('fixture',$adminCorrection,'reverse',
    \NPS\Core\InventoryHistory::conditionHistoryFingerprint($adminReversePreview));
verify($adminReverse>0,true,'admin reversal records history');
verify(wc_get_product($adminHistoryNm)->get_stock_quantity(),5,'admin reversal restores NM');
verify(wc_get_product($adminHistoryLp->get_id())->get_stock_quantity(),0,'admin reversal restores LP');
wp_set_current_user(0);

$parentWithStock = wc_get_product($historyId);
$parentWithStock->set_manage_stock(true);
$parentWithStock->set_stock_quantity(2);
$parentWithStock->save();
$invalid = \NPS\Core\ConditionStockView::forProduct(wc_get_product($historyId));
verify($invalid['conditions'],[],'invalid model fails closed');
verify($invalid['total_stock'],null,'invalid total unknown');
verify($invalid['legacy_editable'],false,'invalid model not editable');
if (!$invalid['condition_error']) throw new RuntimeException('Invalid model must report an error.');
echo "Real WooCommerce condition conversion, history and stock view tests passed (WC " . WC_VERSION . ").\n";
