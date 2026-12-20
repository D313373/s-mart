<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/ingestion.php';
$count = 0;
function check(bool $ok, string $name): void { global $count; if (!$ok) throw new RuntimeException('FAIL: '.$name); $count++; }
function fails(callable $fn, string $error): void { try { $fn(); } catch (Throwable $e) { check($e->getMessage()===$error,$error); return; } throw new RuntimeException('Expected: '.$error); }
function snapshot(string $source = 'ebay'): array {
    return ['source'=>$source,'scope'=>$source==='ebay'?'seller_verified':'store_verified','ids'=>$source==='ebay'?['listing_id'=>'123456789','offer_id'=>'offer_original','variant_id'=>'variation_1']:['product_id'=>'prod_original','variant_id'=>'variant_original'],
        'sku'=>'SAME-SKU','title'=>'Three laptops','price_minor'=>25000,'currency'=>'USD','quantity'=>3,
        'photos'=>['https://images.example.com/original.jpg'],'attributes'=>['RAM'=>'16GB'],'raw'=>['original'=>['keep'=>'all']],
        'remote_updated_at'=>'2026-12-18T00:00:00Z','observed_at'=>'2026-12-18T01:00:00Z'];
}
foreach (['ebay','hostinger'] as $source) {
    $s = snapshot($source); $n = hsSnapshot($s); $id = $n['identity'];
    check($n['snapshot']===$s,'raw preserved '.$source);
    check(hsMatch($n,[['sku'=>$s['sku'],'title'=>$s['title'],'inventory_unit_id'=>7]])['state']==='unmatched','never title/SKU match');
    $map = $id + ['inventory_unit_id'=>7,'verified'=>true,'verification_ref'=>'operator:proof'];
    check(hsMatch($n,[$map])['inventory_unit_id']===7,'verified mapping');
    $wrong = $map; $wrong['scope']='other_account';
    check(hsMatch($n,[$wrong])['state']==='unmatched','account isolation');
    $unverified = $map; $unverified['verified']=false;
    check(hsMatch($n,[$unverified])['state']==='mapping_review_required','unverified blocks duplicate');
    $second=$map; $second['inventory_unit_id']=8;
    check(hsMatch($n,[$map,$second])['state']==='identity_conflict','ambiguous identity');
    $p = hsCandidatePlan($n,['state'=>'unmatched']); $c=$p['candidate'];
    check($c['state']==='pending_approval' && $p['review_alert']['source_payload']['snapshot']===$s,'candidate review payload');
    check(hsCandidatePlan($n,['state'=>'unmatched'],$c)['action']==='duplicate','candidate deduplication');
    foreach (['original_only'=>'approved_original','both'=>'approved_both','hold'=>'held','reject'=>'rejected'] as $outcome=>$state) {
        $a = hsApprovalPlan($c,$outcome,$n['snapshot_hash']);
        check($a['state']===$state && $a['remote_requests']===0 && $a['preserve_original_listing'],'outcome '.$outcome);
        if (in_array($outcome,['original_only','both'],true)) {
            check($a['inventory_row']['qty_on_hand']===3 && $a['inventory_row']['source_payload']===$s,'seed quantity once');
            check(count($a['media_rows'])===1,'reuse media shape');
        } else check($a['inventory_action']==='none','hold/reject no inventory');
    }
    $unit=['id'=>7,'qty_on_hand'=>1,'updated_at'=>'2026-12-18 00:30:00'];
    $verify=['identity'=>$id,'inventory_unit_id'=>7,'verified'=>true,'verification_ref'=>'operator:proof'];
    $a=hsApprovalPlan($c,'both',$n['snapshot_hash'],$unit,$verify);
    check($a['quantity']===1 && $a['inventory_changes']===[],'link cannot increase existing inventory');
    fails(fn()=>hsApprovalPlan($c,'both',$n['snapshot_hash'],$unit),'verified_link_required');
    fails(fn()=>hsApprovalPlan($c,'both',str_repeat('0',64)),'approval_snapshot_changed');
    $edited=$s; $edited['quantity']=4; $edited['remote_updated_at']='2026-12-18T00:40:00Z';
    $r=hsReconcilePlan($unit,$s,$edited,[$map,$map]);
    check($r['quantity_decision']==='block_increase_staff_restock_required' && $r['inventory_changes']===[],'manual increase blocked');
    check(count($r['quantity_targets'])===1 && $r['quantity_targets'][0]['quantity']===1,'dedup targets authoritative qty');
    $edited['quantity']=0;
    check(hsReconcilePlan($unit,$s,$edited,[$map])['quantity_decision']==='defer_to_existing_order_reconciler_do_not_double_decrement','no double decrement');
    $echo=hsDigest(['identity'=>$id,'quantity'=>0]);
    check(hsReconcilePlan($unit,$s,$edited,[$map],$echo)['action']==='own_write_echo','loop suppression');
    $manual=$edited; $manual['title']='Manually edited title';
    check(hsReconcilePlan($unit,$s,$manual,[$map],$echo)['action']==='manual_edit_review','echo must not hide manual content edit');
    $edited['remote_updated_at']=$s['remote_updated_at'];
    check(hsReconcilePlan($unit,$s,$edited,[])['action']==='stale_or_conflicting_snapshot','equal revision changed body');
    $edited['remote_updated_at']='2026-12-17T00:00:00Z';
    check(hsCandidatePlan(hsSnapshot($edited),['state'=>'unmatched'],$c)['action']==='stale_or_conflicting_snapshot','stale observation');
    $different=$s; $different['ids']['variant_id']='other_variant';
    check(hsSnapshot($different)['identity_key']!==$n['identity_key'],'variants distinct');
    check(hsMatch(hsSnapshot($different),[$map])['state']==='mapping_review_required','legacy multivariant mapping blocks');
    fails(fn()=>hsReconcilePlan($unit,$s,$different,[]),'immutable_identity_conflict');
    $calls=0;
    $page=hsDiscover(function($cursor) use (&$calls,$s) { $calls++; return ['items'=>[$s],'next_cursor'=>$cursor===null?'page2':null]; },$source,$s['scope']);
    check($calls===2 && count($page['items'])===1 && $page['complete'],'paged discovery deduplicates');
    fails(fn()=>hsDiscover(fn($cursor)=>['items'=>[$s],'next_cursor'=>'repeat'],$source,$s['scope']),'discovery_cursor_loop');
}
$s=snapshot(); $s['quantity']=-1; fails(fn()=>hsSnapshot($s),'invalid_quantity');
$s=snapshot(); unset($s['ids']['listing_id']); fails(fn()=>hsSnapshot($s),'stable_product_or_listing_id_required');
$s=snapshot(); unset($s['remote_updated_at']); fails(fn()=>hsSnapshot($s),'trusted_revision_required');
// No database connection needed: remote write gate runs before config/SQL.
$pdo = new class extends PDO { public function __construct() {} };
foreach (['create','update','delete'] as $action) {
    $result=hsOutbound($pdo,1,['action'=>$action,'dry_run'=>false]);
    check($result['enabled']===false && $result['remote_requests']===0,'live '.$action.' disabled');
}
echo "PASS: $count assertions; no database or marketplace writes.\n";
