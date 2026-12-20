<?php
declare(strict_types=1);
require_once __DIR__.'/catalog.php';

/** Pure/read-only multi-source planning. No provider writes, SQL writes or Discord calls. */
function hsCanonical(mixed $value): mixed {
    if (!is_array($value)) return $value;
    if (!array_is_list($value)) ksort($value, SORT_STRING);
    foreach ($value as &$item) $item = hsCanonical($item);
    unset($item);
    return $value;
}
function hsDigest(mixed $value): string {
    return hash('sha256', json_encode(hsCanonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
}
function hsIdentity(array $s): array {
    $source = $s['source'] ?? null;
    if (!in_array($source, ['ebay','hostinger'], true)) throw new InvalidArgumentException('unsupported_source');
    $scope = $s['scope'] ?? null; // Verified seller account or store ID; never SKU namespace.
    $ids = $s['ids'] ?? null;
    if (!is_string($scope) || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $scope) || !is_array($ids)) throw new InvalidArgumentException('invalid_identity');
    foreach (['product_id','listing_id','offer_id','variant_id'] as $field) {
        if (isset($ids[$field]) && (!is_string($ids[$field]) || !preg_match('/^[A-Za-z0-9_.:|-]{1,128}$/D', $ids[$field]))) throw new InvalidArgumentException('invalid_marketplace_id');
    }
    $primary = $source === 'hostinger' ? ($ids['product_id'] ?? '') : ($ids['listing_id'] ?? '');
    if ($primary === '') throw new InvalidArgumentException('stable_product_or_listing_id_required');
    // eBay offer-only discovery is insufficient to identify a manually created listing.
    return ['source'=>$source,'scope'=>$scope,'remote_id'=>$primary,'variant_id'=>$ids['variant_id'] ?? ''];
}
function hsSnapshot(array $s): array {
    $identity = hsIdentity($s);
    foreach (['remote_updated_at','observed_at'] as $field) {
        if (!isset($s[$field]) || !is_string($s[$field]) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $s[$field])) throw new InvalidArgumentException('trusted_revision_required');
        try { new DateTimeImmutable($s[$field]); } catch (Throwable $e) { throw new InvalidArgumentException('invalid_timestamp'); }
    }
    if (new DateTimeImmutable($s['remote_updated_at']) > new DateTimeImmutable($s['observed_at'])) throw new InvalidArgumentException('future_revision');
    if (!isset($s['quantity']) || !is_int($s['quantity']) || $s['quantity'] < 0 || $s['quantity'] > 2147483647) throw new InvalidArgumentException('invalid_quantity');
    if (($s['manage_inventory'] ?? true) !== true) throw new InvalidArgumentException('unmanaged_stock_requires_review');
    if (!isset($s['price_minor']) || !is_int($s['price_minor']) || $s['price_minor'] < 0 || !preg_match('/^[A-Z]{3}$/D', $s['currency'] ?? '')) throw new InvalidArgumentException('invalid_price');
    if (!is_string($s['title'] ?? null) || trim($s['title']) === '' || mb_strlen($s['title']) > 500) throw new InvalidArgumentException('invalid_title');
    if (isset($s['sku']) && (!is_string($s['sku']) || mb_strlen($s['sku']) > 128)) throw new InvalidArgumentException('invalid_sku');
    if (!is_array($s['photos'] ?? null) || !is_array($s['attributes'] ?? null) || !is_array($s['raw'] ?? null)) throw new InvalidArgumentException('complete_snapshot_required');
    // Photos/raw attributes remain untouched; unsafe URLs are preserved but never fetched.
    return ['identity'=>$identity,'identity_key'=>hsDigest($identity),'snapshot_hash'=>hsDigest($s),'snapshot'=>$s];
}
/** Adapter supplies normalized authenticated, account-scoped snapshots and an opaque cursor.
 * It must be read-only and resolve eBay Trading listings as well as Inventory API listings.
 * Hostinger adapters must flatten variants without aggregating their quantities. */
function hsDiscover(callable $readPage, string $source, string $scope, int $maxPages = 20): array {
    if ($maxPages < 1 || $maxPages > 100) throw new InvalidArgumentException('invalid_page_limit');
    $cursor = null; $seenCursors = []; $items = [];
    for ($page = 0; $page < $maxPages; $page++) {
        $result = $readPage($cursor);
        if (!is_array($result) || !is_array($result['items'] ?? null) || count($result['items']) > 500) throw new RuntimeException('invalid_discovery_page');
        foreach ($result['items'] as $s) {
            if (!is_array($s) || ($s['source'] ?? '') !== $source || ($s['scope'] ?? '') !== $scope) throw new RuntimeException('discovery_scope_conflict');
            $n = hsSnapshot($s); $key = $n['identity_key'];
            if (isset($items[$key]) && $items[$key]['snapshot_hash'] !== $n['snapshot_hash']) throw new RuntimeException('inconsistent_discovery_snapshot');
            $items[$key] = $n;
        }
        $next = $result['next_cursor'] ?? null;
        if ($next === null) return ['complete'=>true,'items'=>array_values($items),'pages'=>$page+1,'dry_run'=>true];
        if (!is_string($next) || $next === '' || isset($seenCursors[$next])) throw new RuntimeException('discovery_cursor_loop');
        $seenCursors[$next] = true; $cursor = $next;
    }
    return ['complete'=>false,'items'=>array_values($items),'next_cursor'=>$cursor,'dry_run'=>true];
}
/** Verified ledger entries only. Unknown legacy IDs block approval, not silent duplication. */
function hsMatch(array $n, array $mappings): array {
    $units = []; $suspect = false; $id = $n['identity'];
    foreach ($mappings as $m) {
        if (($m['source'] ?? '') !== $id['source'] || ($m['scope'] ?? '') !== $id['scope'] || ($m['remote_id'] ?? '') !== $id['remote_id']) continue;
        if (($m['variant_id'] ?? '') !== $id['variant_id']) { $suspect = true; continue; }
        if (($m['verified'] ?? false) !== true || empty($m['inventory_unit_id']) || empty($m['verification_ref'])) { $suspect = true; continue; }
        $units[(int)$m['inventory_unit_id']] = true;
    }
    if (count($units) > 1) return ['state'=>'identity_conflict'];
    if ($suspect) return ['state'=>'mapping_review_required'];
    if ($units) return ['state'=>'mapped','inventory_unit_id'=>array_key_first($units)];
    return ['state'=>'unmatched'];
}
/** Reads existing Hostinger mappings; eBay IDs require operator/account verification.
 * Existing ebay_sync_meta has no verified seller-scope contract in this deployment. */
function hsExistingMappings(PDO $pdo, array $n): array {
    $id = $n['identity']; $out = [];
    if ($id['source'] === 'hostinger') {
        foreach (hsQuery($pdo, 'SELECT l.*, u.id AS existing_unit_id FROM hostinger_catalog_links l LEFT JOIN inventory_units u ON u.id=l.inventory_unit_id WHERE l.store_id=? AND l.product_id=?', [$id['scope'],$id['remote_id']])->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['source'=>'hostinger','scope'=>$r['store_id'],'remote_id'=>$r['product_id'],'variant_id'=>$r['variant_id'] ?? '', 'inventory_unit_id'=>(int)$r['inventory_unit_id'], 'verified'=>!empty($r['existing_unit_id']) && $r['state']==='synced' && $r['ownership']==='outbound' && !empty($r['last_synced_at']), 'verification_ref'=>'hostinger_catalog_links:'.$r['id']];
        }
    } else {
        foreach (hsQuery($pdo, 'SELECT id FROM inventory_units WHERE BINARY ebay_item_id=? OR (source=? AND BINARY source_item_id=?)', [$id['remote_id'],'ebay',$id['remote_id']])->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = $id + ['inventory_unit_id'=>(int)$r['id'],'verified'=>false,'verification_ref'=>null];
        }
    }
    return $out;
}
function hsCandidatePlan(array $n, array $match, ?array $previous = null): array {
    if ($match['state'] !== 'unmatched') return ['dry_run'=>true,'action'=>$match['state'],'match'=>$match,'remote_requests'=>0];
    if ($previous) {
        if ($previous['identity_key'] !== $n['identity_key']) throw new RuntimeException('candidate_identity_conflict');
        if ($previous['snapshot_hash'] === $n['snapshot_hash']) return ['dry_run'=>true,'action'=>'duplicate','candidate'=>$previous];
        if (new DateTimeImmutable($n['snapshot']['remote_updated_at']) <= new DateTimeImmutable($previous['snapshot']['remote_updated_at'])) return ['dry_run'=>true,'action'=>'stale_or_conflicting_snapshot'];
        // Even a newer observation invalidates the staff's reviewed snapshot.
        if (in_array($previous['state'] ?? '', ['approved_original','approved_both','rejected'], true)) return ['dry_run'=>true,'action'=>'manual_edit_review','snapshot'=>$n['snapshot']];
    }
    $candidate = $n + ['state'=>'pending_approval','original_source'=>$n['identity']['source']];
    return ['dry_run'=>true,'action'=>$previous ? 'refresh_candidate' : 'create_candidate','candidate'=>$candidate,
        'review_alert'=>['alert_type'=>'catalog_import_candidate','source_item_id'=>$n['identity_key'],'status'=>'open','reason'=>'Unmapped marketplace product: staff approval required','source_payload'=>$candidate],
        'discord_dispatch'=>'blocked_existing_workflow_adapter_missing','remote_requests'=>0];
}
function hsFieldPolicy(): array {
    return ['identity'=>'immutable marketplace/account/variant identifiers; changes require verified remapping',
        'quantity'=>'MariaDB after approval; initialize once on new unit; linking never adds stock; decreases require authoritative order/reconciliation evidence; increases require staff restock',
        'title_description_sku_price_photos_attributes'=>'origin marketplace seeds new unit only; after approval MariaDB owns canonical fields; manual remote edits are review proposals, not overwrites',
        'channel_only_fields'=>'marketplace owns SEO, listing policies, sale settings and channel metadata; never overwrite',
        'publication'=>'staff outcome controls channels; no deletion or automatic cross-publishing',
        'revision'=>'compare trusted remote revision plus reviewed snapshot hash and exact MariaDB updated_at; ambiguous/stale revisions block writes'];
}
/** Plan only. Existing insertBatch cannot safely apply this: it overwrites on duplicate. */
function hsApprovalPlan(array $candidate, string $outcome, string $reviewedHash, ?array $unit = null, ?array $verification = null): array {
    $states = ['original_only'=>'approved_original','both'=>'approved_both','hold'=>'held','reject'=>'rejected'];
    if (!isset($states[$outcome])) throw new InvalidArgumentException('invalid_approval_outcome');
    $n = hsSnapshot($candidate['snapshot']);
    if (($candidate['identity_key'] ?? '') !== $n['identity_key'] || ($candidate['snapshot_hash'] ?? '') !== $n['snapshot_hash'] || !hash_equals($n['snapshot_hash'],$reviewedHash)) throw new RuntimeException('approval_snapshot_changed');
    if (!in_array($candidate['state'] ?? '', ['pending_approval','held'], true)) throw new RuntimeException('candidate_not_pending');
    $plan = ['dry_run'=>true,'state'=>$states[$outcome],'identity'=>$n['identity'],'remote_requests'=>0,'field_policy'=>hsFieldPolicy()];
    if (in_array($outcome,['hold','reject'],true)) return $plan + ['inventory_action'=>'none','preserve_original_listing'=>true];
    $s = $n['snapshot'];
    if ($unit !== null) {
        if (empty($unit['id']) || empty($unit['updated_at']) || $verification === null || ($verification['verified'] ?? false) !== true || empty($verification['verification_ref']) || ($verification['inventory_unit_id'] ?? null) !== (int)$unit['id'] || ($verification['identity'] ?? null) !== $n['identity']) throw new RuntimeException('verified_link_required');
        if (!isset($unit['qty_on_hand']) || !is_numeric($unit['qty_on_hand']) || (int)$unit['qty_on_hand'] < 0) throw new RuntimeException('inventory_quantity_review_required');
        $plan += ['inventory_action'=>'link_existing','inventory_unit_id'=>(int)$unit['id'],'expected_inventory_updated_at'=>$unit['updated_at'],'quantity'=>(int)$unit['qty_on_hand'],'inventory_changes'=>[]];
    } else {
        // Account+variant identity fits the existing unique source/source_item_id key.
        $row = ['source'=>$s['source'],'source_item_id'=>'remote:'.$n['identity_key'],'title'=>$s['title'],'sku'=>$s['sku'] ?? null,
            'status'=>'review','qty_on_hand'=>$s['quantity'],'price_minor'=>$s['price_minor'],'currency'=>$s['currency'],
            'description_html'=>$s['description_html'] ?? null,'item_specifics'=>$s['attributes'],
            'source_payload'=>$s,'ebay_inventory_item'=>$s['raw']['ebay_inventory_item'] ?? new stdClass(), 'ebay_offer'=>$s['raw']['ebay_offer'] ?? new stdClass()];
        if ($s['source'] === 'ebay') $row += ['ebay_item_id'=>$s['ids']['listing_id'],'ebay_offer_id'=>$s['ids']['offer_id'] ?? null,'ebay_sku'=>$s['sku'] ?? null,'ebay_offer_listing'=>$s['raw']['ebay_offer_listing'] ?? null];
        $media = [];
        foreach ($s['photos'] as $photo) {
            $url = is_string($photo) ? $photo : ($photo['url'] ?? null);
            if (!is_string($url) || !hsPublicImage($url)) continue;
            $media[hsDigest($url)] = ['media_hash'=>hsDigest($url),'filename'=>null,'media_type'=>null,'source_payload'=>['url'=>$url,'original_source'=>$s['source'],'original_photo'=>$photo]];
        }
        $plan += ['inventory_action'=>'create_once','inventory_row'=>$row,'media_rows'=>array_values($media),'quantity'=>$s['quantity'],
            'preconditions'=>['recheck_all_stable_ids_under_lock','no_existing_source_identity','fresh_remote_snapshot_matches_reviewed_hash','atomic_inventory_media_mapping_candidate_operation_transaction']];
    }
    return $plan + ['preserve_original_listing'=>true,'authorized_channels'=>$outcome === 'both' ? ['ebay','hostinger'] : [$s['source']],
        'cross_publish'=>'blocked_until_existing_publisher_and_approval_adapter_verified',
        'apply'=>'blocked_existing_workflow_and_reconciliation_adapters_missing'];
}
/** Safe reconciliation proposal, not a second inventory engine. No sum/max of channel stock. */
function hsReconcilePlan(array $unit, array $previous, array $incoming, array $linkedChannels, ?string $echoHash = null): array {
    $old = hsSnapshot($previous); $new = hsSnapshot($incoming);
    if ($old['identity'] !== $new['identity']) throw new RuntimeException('immutable_identity_conflict');
    $base = ['dry_run'=>true,'remote_requests'=>0,'inventory_changes'=>[]];
    if ($old['snapshot_hash'] === $new['snapshot_hash']) return $base + ['action'=>'duplicate'];
    if (new DateTimeImmutable($incoming['remote_updated_at']) <= new DateTimeImmutable($previous['remote_updated_at'])) return $base + ['action'=>'stale_or_conflicting_snapshot'];
    $manualContentChange = false;
    foreach (['title','description_html','sku','price_minor','currency','photos','attributes','ids','raw'] as $field) {
        if (hsDigest($previous[$field] ?? null) !== hsDigest($incoming[$field] ?? null)) $manualContentChange = true;
    }
    // A quantity echo must not hide a simultaneous manual title/price/photo edit.
    if (!$manualContentChange && $echoHash !== null && hash_equals($echoHash, hsDigest(['identity'=>$new['identity'],'quantity'=>$incoming['quantity']]))) return $base + ['action'=>'own_write_echo'];
    if (!isset($unit['qty_on_hand']) || !is_numeric($unit['qty_on_hand']) || (int)$unit['qty_on_hand'] < 0 || empty($unit['updated_at'])) throw new RuntimeException('inventory_revision_required');
    $changed = [];
    foreach (['title','description_html','sku','price_minor','currency','photos','attributes','quantity','ids'] as $field) if (hsDigest($previous[$field] ?? null) !== hsDigest($incoming[$field] ?? null)) $changed[] = $field;
    $quantity = (int)$unit['qty_on_hand']; $targets = [];
    foreach ($linkedChannels as $link) {
        if (($link['verified'] ?? false) !== true || ($link['inventory_unit_id'] ?? null) !== (int)$unit['id'] || empty($link['verification_ref']) || !in_array($link['source'] ?? '', ['ebay','hostinger'], true) || empty($link['scope']) || empty($link['remote_id']) || !array_key_exists('variant_id',$link)) throw new RuntimeException('verified_channel_required');
        $target = array_intersect_key($link,array_flip(['source','scope','remote_id','variant_id']));
        $targets[hsDigest($target)] = ['identity'=>$target,'quantity'=>$quantity,'expected_inventory_updated_at'=>$unit['updated_at'],
            'operation_key'=>hsDigest([$unit['id'],$unit['updated_at'],$target,$quantity]),'requires_fresh_remote_read'=>true];
    }
    return $base + ['action'=>'manual_edit_review','changed_fields'=>$changed,'proposed_quantity'=>$incoming['quantity'],
        'quantity_decision'=>$incoming['quantity'] > $quantity ? 'block_increase_staff_restock_required' : ($incoming['quantity'] < $quantity ? 'defer_to_existing_order_reconciler_do_not_double_decrement' : 'no_stock_change'),
        'quantity_targets'=>array_values($targets),'field_policy'=>hsFieldPolicy(),
        'apply'=>'blocked_existing_reconciler_missing; do not execute targets until order/manual edit reconciliation completes'];
}
