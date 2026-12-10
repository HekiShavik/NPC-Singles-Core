<?php
define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
require __DIR__ . '/../includes/Meta.php';
require __DIR__ . '/../includes/Migration/ConditionMigration/Preflight.php';
require __DIR__ . '/../includes/Migration/ConditionMigration/CatalogConflicts.php';
require __DIR__ . '/../includes/Migration/ConditionMigration/ReservedStock.php';

use NPS\Core\Migration\ConditionMigration\CatalogConflicts;
use NPS\Core\Migration\ConditionMigration\ReservedStock;
use NPS\Core\Migration\ConditionMigration\Preflight;

function same($actual, $expected, string $test): void
{
    if ($actual !== $expected) throw new RuntimeException($test . ': ' . var_export($actual, true));
}
function update_meta_cache($type, $ids): void { $GLOBALS['primed'] = $ids; }
function get_post_meta($id): array { return $GLOBALS['productMeta'][$id] ?? []; }

class FakeWpdb
{
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public string $last_error = '';
    public array $queries = [];
    public array $responses = [];

    public function prepare(string $sql, array $args): string
    {
        same(preg_match_all('/%[sd]/', $sql), count($args), 'placeholder count');
        $this->queries[] = ['sql'=>$sql,'args'=>$args];
        return $sql;
    }
    public function get_results($sql, $format): array { return array_shift($this->responses) ?? []; }
    public function get_col($sql): array { return array_shift($this->responses) ?? []; }
}
$wpdb = new FakeWpdb();
$providers = [
    'pokemon'=>['card_id'=>'_psw_card_id','set_id'=>'_psw_set_id','finish'=>'_psw_finish','language'=>'_psw_lang'],
    'magic'=>['card_id'=>'_msw_card_id','set_id'=>'_msw_set_id','finish'=>'_msw_finish','language'=>'_msw_lang'],
];
$base = ['_psw_card_id'=>['fo-1'],'_psw_set_id'=>['fo'],'_psw_finish'=>['holo'],'_psw_lang'=>['JP']];
$GLOBALS['productMeta'] = [
    1=>$base,
    999=>['_nps_game'=>['pokemon'],'_nps_card_id'=>['FO-1'],'_nps_set_id'=>['fo'],'_nps_finish'=>['HOLO'],'_nps_language'=>['JA']],
    1000=>array_replace($base,['_psw_finish'=>['normal']]),
    1001=>array_replace($base,['_psw_lang'=>['EN']]),
    1002=>['_msw_card_id'=>['fo-1'],'_msw_set_id'=>['fo'],'_msw_finish'=>['holo'],'_msw_lang'=>['JA']],
    1003=>['_psw_card_id'=>['fo-1']],
];
$row=Preflight::identity($base,$providers)+['id'=>1,'status'=>'candidate'];
$wpdb->responses = [
    array_map(static fn($id)=>['product_id'=>(string)$id,'card_key'=>'fo-1'],array_keys($GLOBALS['productMeta'])),
    [['source_id'=>'1','peer_id'=>'2000']],
];
same(CatalogConflicts::forRows([$row],$providers), [
    1=>['AMBIGUOUS_CARD_PEER:1003','DUPLICATE_CARD_IDENTITY:999','DUPLICATE_SKU:2000']
], 'cross-page duplicate and ambiguous identity');
same($wpdb->queries[0]['args'],['_nps_card_id','_psw_card_id','_msw_card_id','fo-1'],'all provider keys');
same(str_contains($wpdb->queries[0]['sql'],'p.ID >'),false,'no page cursor restriction');
same(str_contains($wpdb->queries[1]['sql'],"'product_variation'"),true,'SKU includes variations');
same($wpdb->queries[1]['args'],[1],'SKU source page');
same($GLOBALS['primed'],[1,999,1000,1001,1002,1003],'peer meta primed');
same(CatalogConflicts::peerIssue($row,Preflight::identity($GLOBALS['productMeta'][1002],$providers)),null,'other game');
same(CatalogConflicts::peerIssue($row,Preflight::identity($GLOBALS['productMeta'][1000],$providers)),null,'other finish');
same(CatalogConflicts::peerIssue($row,Preflight::identity($GLOBALS['productMeta'][1001],$providers)),null,'other language');
same(CatalogConflicts::forRows([array_replace($row,['status'=>'review'])],$providers),[],'already blocked');
$wpdb->last_error='DB failure';
$failed=false;
try { CatalogConflicts::forRows([$row],$providers); } catch (RuntimeException $e) { $failed=true; }
same($failed,true,'catalog query failure blocks');

$wpdb=new FakeWpdb();
same(ReservedStock::forProducts([]),[],'empty reservation scan');
same($wpdb->queries,[],'no empty query');
$wpdb->responses=[['2']];
same(ReservedStock::forProducts([0,2,2,3]),[2=>true],'reservation result');
same($wpdb->queries[0]['args'],[2,3],'unique positive IDs');
same(str_contains($wpdb->queries[0]['sql'],'wp_wc_reserved_stock'),true,'Woo table');
same(str_contains($wpdb->queries[0]['sql'],'expires > NOW()'),true,'DB clock');
$wpdb->queries=[];
$wpdb->responses=[['1'],['101']];
same(ReservedStock::forProducts(range(1,101)),[1=>true,101=>true],'bounded reservation batches');
same(array_map(static fn($q)=>count($q['args']),$wpdb->queries),[100,1],'chunk sizes');
$wpdb->last_error='DB failure';
$failed=false;
try { ReservedStock::forProducts([1]); } catch (RuntimeException $e) { $failed=true; }
same($failed,true,'reservation query failure blocks');
echo "Condition migration catalog and reservation tests passed.\n";
