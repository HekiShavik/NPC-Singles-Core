<?php
define('ABSPATH', __DIR__ . '/');
require __DIR__ . '/../includes/Condition.php';
require __DIR__ . '/../includes/HistoryStockReference.php';
require __DIR__ . '/../includes/ConditionReclassificationPlan.php';

use NPS\Core\ConditionReclassificationPlan as Plan;

function same($actual, $expected, string $name): void {
    if ($actual !== $expected) throw new RuntimeException($name . ': ' . var_export($actual, true));
}
function fails(callable $fn, string $class): void {
    try { $fn(); } catch (Throwable $e) { if ($e instanceof $class) return; throw $e; }
    throw new RuntimeException('Expected ' . $class);
}
$tx = ['id'=>10,'type'=>'normal','rolled_back_at'=>null];
$line = [
    'id'=>1,'product_id'=>100,'card_id'=>'fo-1','finish'=>'holo','lang'=>'EN',
    'action'=>'stock_changed','qty_before'=>'5','qty_after'=>'8','delta_qty'=>'3',
];
$line2 = array_replace($line,['id'=>2,'qty_before'=>'8','qty_after'=>'10','delta_qty'=>'2']);
$resolve = static fn($line,$target)=>[
    'source_id'=>101,'source_stock'=>10,'target_id'=>102,'target_stock'=>2,'later_history'=>false
];
$p = Plan::build($tx,[$line,$line2],'LP',$resolve);
same($p['eligible'],true,'valid plan');
same($p['quantity'],5,'only transaction delta');
same($p['moves'][0]['source_after'],5,'earlier NM stock preserved');
same($p['moves'][0]['target_after'],7,'existing LP stock preserved');
same($p['moves'][0]['line_ids'],[1,2],'line references');
same($p['requires_confirmation'],false,'no observed later change');
$missing = static fn()=>['source_id'=>101,'source_stock'=>8,'target_id'=>null,'target_stock'=>0];
$p = Plan::build($tx,[$line],'Light Played',$missing);
same($p['moves'][0]['target_id'],null,'new variant required');
same($p['moves'][0]['target_after'],3,'new variant stock');
$later = static fn()=>['source_id'=>101,'source_stock'=>8,'target_id'=>102,'target_stock'=>0,'later_history'=>true];
same(Plan::build($tx,[$line],'lp',$later)['requires_confirmation'],true,'later movement with equal stock');
$changed = static fn()=>['source_id'=>101,'source_stock'=>6,'target_id'=>102,'target_stock'=>0];
same(Plan::build($tx,[$line],'lp',$changed)['requires_confirmation'],true,'stock changed but sufficient');
$low = static fn()=>['source_id'=>101,'source_stock'=>2,'target_id'=>102,'target_stock'=>0];
$p=Plan::build($tx,[$line],'lp',$low);
same($p['eligible'],false,'insufficient stock blocks');
same($p['conflicts'][0]['issue'],'INSUFFICIENT_NM_STOCK','stock issue');
foreach ([
    ['qty_after'=>'4','delta_qty'=>'-1'],
    ['delta_qty'=>'4'],
    ['action'=>'deleted_product'],
    ['qty_before'=>'5.5'],
    ['product_id'=>0],
] as $patch) {
    same(Plan::build($tx,[array_replace($line,$patch)],'lp',$resolve)['eligible'],false,'invalid historical line');
}
same(Plan::build($tx,[$line,array_replace($line2,['qty_before'=>'9','delta_qty'=>'1'])],'lp',$resolve)['eligible'],false,'discontinuous history');
same(Plan::build($tx,[$line,array_replace($line2,['lang'=>'JA'])],'lp',$resolve)['eligible'],false,'identity mismatch');
same(Plan::build($tx,[],'lp',$resolve)['eligible'],false,'empty history');
same(Plan::build($tx,[array_replace($line,['qty_after'=>'5','delta_qty'=>'0'])],'lp',$resolve)['eligible'],false,'zero delta only');
same(Plan::build($tx,[$line],'lp',static function(){throw new DomainException('missing marker');})['eligible'],false,'missing migration reference');
fails(fn()=>Plan::build($tx,[$line],'NM',$resolve),InvalidArgumentException::class);
fails(fn()=>Plan::build($tx,[$line],'invalid',$resolve),InvalidArgumentException::class);
fails(fn()=>Plan::build($tx,[$line],'lp',$resolve,true),DomainException::class);
fails(fn()=>Plan::build(array_replace($tx,['rolled_back_at'=>'now']),[$line],'lp',$resolve),DomainException::class);
fails(fn()=>Plan::build(array_replace($tx,['type'=>'rollback']),[$line],'lp',$resolve),DomainException::class);
$explicit = array_replace($line, ['product_id'=>101,'meta_json'=>'{"parent_id":100,"condition":"nm"}']);
same(Plan::build($tx,[$explicit],'lp',$later)['moves'][0]['parent_id'],100,'explicit NM uses parent identity');
same(Plan::build($tx,[$explicit],'lp',$later)['eligible'],true,'explicit NM uses same planner');
same(Plan::build($tx,[array_replace($explicit,['meta_json'=>'{"parent_id":100,"condition":"lp"}'])],'lp',$later)['eligible'],false,'non-NM lines are not silently moved');
same(Plan::build($tx,[$line,array_replace($explicit,['id'=>2])],'lp',$later)['eligible'],false,'same stock reference cannot be counted twice');
same(\NPS\Core\HistoryStockReference::identity($line)['condition'],'nm','historical default NM');
echo "Condition history preview tests passed.\n";
