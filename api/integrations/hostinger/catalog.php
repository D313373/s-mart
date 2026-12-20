<?php
declare(strict_types=1);

function hsEnv(string $name): string {
    $value = getenv($name);
    if (($value === false || trim($value) === '') && in_array($name,
        ['HOSTINGER_ECOMMERCE_API_KEY','HOSTINGER_ECOMMERCE_STORE_ID','HOSTINGER_ECOMMERCE_SALES_CHANNEL_ID',
         'HOSTINGER_CATALOG_APPLY','HOSTINGER_CATALOG_UNIT_ID','HOSTINGER_CATALOG_BATCH_APPLY'],true)) {
        $file=dirname(__DIR__,3).'/private/hostinger-config.php';
        if (is_file($file)) {
            $config=require $file;
            $value=is_array($config)?($config[$name]??false):false;
        }
    }
    if ($value === false || trim($value) === '') throw new RuntimeException('hostinger_configuration_missing');
    return trim($value);
}
function hsConfig(): array {
    $store = hsEnv('HOSTINGER_ECOMMERCE_STORE_ID');
    $channel = hsEnv('HOSTINGER_ECOMMERCE_SALES_CHANNEL_ID');
    if (!preg_match('/^store_[A-Za-z0-9_-]{1,120}$/D', $store) || !preg_match('/^scha_[A-Za-z0-9_-]{1,120}$/D', $channel)) throw new RuntimeException('hostinger_configuration_invalid');
    return [$store, $channel];
}
function hsQuery(PDO $pdo, string $sql, array $values = []): PDOStatement {
    $stmt = $pdo->prepare($sql); $stmt->execute($values); return $stmt;
}
function hsApi(string $store, string $method, string $path, ?array $payload = null): array {
    $token = hsEnv('HOSTINGER_ECOMMERCE_API_KEY');
    if (preg_match('/[\r\n]/', $token)) throw new RuntimeException('hostinger_configuration_invalid');
    $pace=getenv('HOSTINGER_CATALOG_PACE_MS');
    $pace=$pace!==false?max(0,min(10000,(int)$pace)):250;
    if ($pace>0) usleep($pace*1000);
    $curl = curl_init('https://developers.hostinger.com/api/ecommerce/v1/stores/'.rawurlencode($store).$path);
    $retryAfter=null;
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 25, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'SMartSync/1.0 (+https://example.com)',
        CURLOPT_HEADERFUNCTION => static function($handle,string $header) use (&$retryAfter): int {
            if (preg_match('/^Retry-After:\s*(\d+)\s*$/i',trim($header),$m)) $retryAfter=(int)$m[1];
            return strlen($header);
        },
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$token,
            'Accept: application/json','Content-Type: application/json']]);
    if ($payload !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
    $raw = curl_exec($curl); $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE); curl_close($curl);
    // Never retry writes, and never return provider response text or credentials to clients.
    if ($status===429) {
        if ($retryAfter!==null) header('Retry-After: '.min(3600,$retryAfter));
        throw new RuntimeException('hostinger_rate_limited');
    }
    if ($raw === false || $status < 200 || $status >= 300) throw new RuntimeException('hostinger_remote_failure');
    $data = json_decode($raw, true);
    if (!is_array($data)) throw new RuntimeException('hostinger_remote_failure');
    return $data;
}
function hsPublicImage(string $url): bool {
    $p = parse_url($url);
    if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || (isset($p['port']) && $p['port'] !== 443) || strlen($url) > 2048) return false;
    $host = $p['host'];
    if (filter_var($host, FILTER_VALIDATE_IP)) return (bool)filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    return strpos($host, '.') !== false && !preg_match('/(?:^|\.)(?:localhost|local|internal|test|invalid)$/i', $host);
    // Hostinger itself resolves, checks private/reserved destinations and scans the image.
}
function hsCollectionFor(PDO $pdo, string $categoryId): ?string {
    if ($categoryId === '') return null;
    try {
        $id = hsQuery($pdo,'SELECT hostinger_collection_id FROM category_map WHERE ebay_category_id=?',[$categoryId])->fetchColumn();
    } catch (Throwable $e) { return null; }
    return is_string($id) && preg_match('/^pcol_[A-Za-z0-9_-]{1,120}$/D',$id) ? $id : null;
}
function hsPendingImages(array $plan, array $attached, int $limit): array {
    if ($attached && ($plan['unit_source'] ?? '') === 'ebay') return [];
    return array_slice(array_values(array_filter($plan['images'],
        static fn($url)=>!in_array($url,$attached,true))),0,$limit);
}
function hsRemoteCatalog(callable $api, string $store, string $sku): array {
    $items=[]; $candidates=[];
    for ($page=1;$page<=100;$page++) {
        $result=$api($store,'GET','/products?page='.$page.'&include%5B%5D=variants');
        $rows=$result['data']??null;
        if (!is_array($rows)) throw new RuntimeException('hostinger_remote_shape_conflict');
        foreach ($rows as $product) {
            if (!is_array($product) || !is_string($product['id']??null) || !is_array($product['variants']??null))
                throw new RuntimeException('hostinger_remote_shape_conflict');
            $variants=[];
            foreach ($product['variants'] as $variant) {
                if (!is_array($variant) || !is_string($variant['id']??null)) throw new RuntimeException('hostinger_remote_shape_conflict');
                $variants[]=$variant['id'];
                if ($sku!=='' && strcasecmp($sku,(string)($variant['sku']??''))===0)
                    $candidates[]=['product_id'=>$product['id'],'variant_id'=>$variant['id']];
            }
            sort($variants,SORT_STRING);
            $items[]=['product_id'=>$product['id'],'variants'=>$variants];
        }
        $total=$result['meta']['total']??null;
        if ($total!==null && count($items)>=(int)$total) break;
        if (!$rows) break;
        if ($page===100) throw new RuntimeException('hostinger_catalog_incomplete');
    }
    usort($items,static fn($a,$b)=>strcmp($a['product_id'],$b['product_id']));
    return ['catalog_digest'=>hash('sha256',json_encode($items,JSON_THROW_ON_ERROR)),
        'remote_products_count'=>count($items),'exact_sku_candidates'=>$candidates];
}
function hsUnitPrice(array $unit): array {
    $minor=$unit['price_minor']??null;
    $currency=strtoupper((string)($unit['currency']??''));
    $offer=json_decode((string)($unit['ebay_offer']??''),true);
    $money=is_array($offer)?($offer['pricingSummary']['price']??null):null;
    $list=(string)($unit['list_price']??'');
    if ($list!=='' && preg_match('/^\d{1,9}\.\d{2}$/D',$list)) {
        if ($currency==='' && is_array($money)) $currency=strtoupper((string)($money['currency']??''));
        if (!preg_match('/^[A-Z]{3}$/D',$currency)) throw new RuntimeException('hostinger_invalid_unit');
        [$whole,$cents]=explode('.',$list);
        return [(int)$whole*100+(int)$cents,$currency];
    }
    if ($minor!==null && preg_match('/^\d+$/D',(string)$minor) && preg_match('/^[A-Z]{3}$/D',$currency))
        return [(int)$minor,$currency];
    throw new RuntimeException('hostinger_invalid_unit');
}
function hsPlan(PDO $pdo, int $unitId, string $action, array $config): array {
    [$store, $channel] = $config;
    $unit = hsQuery($pdo, 'SELECT * FROM inventory_units WHERE id=?', [$unitId])->fetch();
    if (!$unit) throw new RuntimeException('hostinger_unit_not_found');
    $link = hsQuery($pdo, 'SELECT * FROM hostinger_catalog_links WHERE store_id=? AND channel_id=? AND inventory_unit_id=?', [$store,$channel,$unitId])->fetch();
    if ($link && $link['ownership'] !== 'outbound') throw new RuntimeException('hostinger_ownership_conflict');
    if ($action !== 'create' && (!$link || !$link['product_id'] || $link['state'] === 'deleted')) throw new RuntimeException('hostinger_mapping_required');
    if ($action === 'create' && $link && ($link['product_id'] || $link['state'] !== 'new')) throw new RuntimeException('hostinger_mapping_exists');
    $payload = [];
    $images = [];
    $variant = [];
    if ($action !== 'delete') {
        $name = trim((string)$unit['title']);
        $description = (string)($unit['description_html'] ?? '');
        [$price,$currency]=hsUnitPrice($unit);
        if ($name === '' || mb_strlen($name) > 255 || mb_strlen($description) > 5000 || $price > 200000000000 || $unit['qty_on_hand'] === null || (int)$unit['qty_on_hand'] < 0) throw new RuntimeException('hostinger_invalid_unit');
        // Physical create publishes immediately: never publish a review/sold/archived unit.
        if ($action === 'create' && !in_array($unit['status'], ['active','live'], true)) throw new RuntimeException('hostinger_unit_not_active');
        $payload = ['name'=>$name, 'description'=>$description];
        if ($action === 'create') $payload += ['price'=>(int)$price, 'currency'=>strtolower($currency)];
        else $payload['status'] = in_array($unit['status'], ['active','live'], true) ? 'published' : 'draft';
        $variant = ['sku'=>(string)($unit['sku'] ?? ''), 'inventory_quantity'=>(int)$unit['qty_on_hand'], 'manage_inventory'=>true, 'prices'=>[['amount'=>(int)$price, 'currency'=>strtolower($currency)]]];
        foreach (mediaRows($pdo, $unitId) as $media) if (!empty($media['url']) && hsPublicImage($media['url'])) $images[] = $media['url'];
        if (!$images && ($unit['source'] ?? '') === 'ebay' &&
            !empty($unit['ebay_item_id']) &&
            (string)($unit['source_item_id'] ?? '') === (string)$unit['ebay_item_id']) {
            $source=json_decode((string)($unit['source_payload'] ?? ''),true);
            if (is_array($source) && ($source['kind'] ?? '') === 'ebay_trading_listing' &&
                (string)($source['item_id'] ?? '') === (string)$unit['ebay_item_id'] &&
                is_array($source['image_urls'] ?? null)) {
                foreach (array_slice($source['image_urls'],0,24) as $url) {
                    if (!is_string($url) || !hsPublicImage($url) ||
                        !preg_match('/(?:^|\.)(?:ebayimg|ebaystatic)\.com$/i',(string)parse_url($url,PHP_URL_HOST))) continue;
                    $images[]=$url;
                }
            }
        }
        $images = array_values(array_unique($images));
        $collectionId = hsCollectionFor($pdo, (string)($unit['category_id'] ?? ''));
        $collectionPending = $collectionId !== null && ($link['collection_id'] ?? null) !== $collectionId;
    }
    return ['store_id'=>$store, 'channel_id'=>$channel, 'unit_id'=>$unitId, 'action'=>$action,
        'product_id'=>$link['product_id'] ?? null, 'product'=>$payload, 'variant'=>$variant, 'images'=>$images,
        'unit_source'=>(string)($unit['source'] ?? ''),
        'collection_id'=>$collectionId ?? null, 'collection_pending'=>$collectionPending ?? false,
        'category_id'=>(string)($unit['category_id'] ?? '')];
}
/** Explicit staff-confirmed link of an existing remote identity; never adjusts physical stock. */
function hsLinkExisting(PDO $pdo,int $unitId,array $input,array $config,callable $api,bool $dry): array {
    [$store,$channel]=$config;
    $productId=$input['product_id']??null; $variantId=$input['variant_id']??null;
    if (!is_string($productId) || !preg_match('/^prod_[A-Za-z0-9_-]{1,120}$/D',$productId) ||
        !is_string($variantId) || !preg_match('/^variant_[A-Za-z0-9_-]{1,120}$/D',$variantId))
        throw new RuntimeException('hostinger_invalid_request');
    $unit=hsQuery($pdo,'SELECT id,sku,qty_on_hand,status FROM inventory_units WHERE id=?',[$unitId])->fetch();
    if (!$unit) throw new RuntimeException('hostinger_unit_not_found');
    $remote=$api($store,'GET','/products?product_ids='.rawurlencode($productId).'&include%5B%5D=variants&include%5B%5D=media');
    $products=$remote['data']??[];
    if (count($products)!==1 || ($products[0]['id']??null)!==$productId ||
        ($products[0]['type']??null)!=='physical' || count($products[0]['variants']??[])!==1 ||
        ($products[0]['variants'][0]['id']??null)!==$variantId)
        throw new RuntimeException('hostinger_remote_shape_conflict');
    $variant=$products[0]['variants'][0];
    $preview=['unit_id'=>$unitId,'product_id'=>$productId,'variant_id'=>$variantId,
        'unit_sku'=>$unit['sku'],'remote_sku'=>$variant['sku']??null,
        'unit_quantity'=>(int)$unit['qty_on_hand'],'remote_quantity'=>(int)($variant['inventory_quantity']??0),
        'remote_manage_inventory'=>!empty($variant['manage_inventory'])];
    if ($dry) return ['dry_run'=>true,'review'=>$preview,'remote_requests'=>'read_only'];
    $ref=$input['verification_ref']??null;
    if (($input['confirm_link']??false)!==true || !is_string($ref) ||
        !preg_match('#^[A-Za-z0-9:_/-]{8,128}$#D',$ref)) throw new RuntimeException('hostinger_link_verification_required');
    $key=$input['idempotency_key']??null;
    if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{16,128}$/D',$key))
        throw new RuntimeException('hostinger_idempotency_key_required');
    $hash=hash('sha256',json_encode([$store,$channel,$unitId,$productId,$variantId,$ref],JSON_THROW_ON_ERROR));
    $lock='hs:'.substr(hash('sha256',$store.':'.$unitId),0,48);
    if ((int)hsQuery($pdo,'SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) throw new RuntimeException('hostinger_sync_busy');
    try {
        $pdo->beginTransaction();
        $op=hsQuery($pdo,"SELECT payload_hash,state,result FROM hostinger_sync_operations WHERE direction='outbound' AND request_key=? FOR UPDATE",[$key])->fetch();
        if ($op) {
            if (!hash_equals($op['payload_hash'],$hash)) throw new RuntimeException('hostinger_idempotency_conflict');
            if ($op['state']!=='complete') throw new RuntimeException('hostinger_reconciliation_required');
            $result=json_decode($op['result'],true,32,JSON_THROW_ON_ERROR);
            $pdo->commit();
            return ['duplicate'=>true,'result'=>$result['result']??$result];
        }
        $existing=hsQuery($pdo,'SELECT product_id,variant_id FROM hostinger_catalog_links WHERE store_id=? AND channel_id=? AND inventory_unit_id=? FOR UPDATE',[$store,$channel,$unitId])->fetch();
        $claimed=hsQuery($pdo,'SELECT inventory_unit_id FROM hostinger_catalog_links WHERE store_id=? AND product_id=? FOR UPDATE',[$store,$productId])->fetch();
        if ($existing || $claimed) throw new RuntimeException('hostinger_mapping_exists');
        hsQuery($pdo,"INSERT INTO hostinger_catalog_links (store_id,channel_id,inventory_unit_id,product_id,variant_id,state)
            VALUES (?,?,?,?,?,'linked')",[$store,$channel,$unitId,$productId,$variantId]);
        $result=['ok'=>true,'action'=>'link','unit_id'=>$unitId,'product_id'=>$productId,'variant_id'=>$variantId];
        hsQuery($pdo,"INSERT INTO hostinger_sync_operations (request_key,direction,payload_hash,inventory_unit_id,state,result)
            VALUES (?,'outbound',?,?,'complete',?)",[$key,$hash,$unitId,
            json_encode(['result'=>$result,'verification_ref'=>$ref],JSON_THROW_ON_ERROR)]);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally { hsQuery($pdo,'SELECT RELEASE_LOCK(?)',[$lock]); }
}
/** Resume a known create response only when the saved identity still matches an untouched remote product. */
function hsRecoverKnownCreate(PDO $pdo,int $unitId,array $input,array $config,callable $api,bool $dry): array {
    [$store,$channel]=$config;
    $key=$input['idempotency_key']??null;
    if (!$dry && (($input['confirm_reconcile']??false)!==true ||
        !is_string($key) || !preg_match('/^[A-Za-z0-9_-]{16,128}$/D',$key)))
        throw new RuntimeException('hostinger_reconciliation_required');
    $lock='hs:'.substr(hash('sha256',$store.':'.$unitId),0,48);
    if (!$dry && (int)hsQuery($pdo,'SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1)
        throw new RuntimeException('hostinger_sync_busy');
    try {
        if (!$dry) {
            $prior=hsQuery($pdo,"SELECT state,result FROM hostinger_sync_operations WHERE direction='outbound' AND request_key=?",[$key])->fetch();
            if ($prior) {
                if ($prior['state']!=='complete') throw new RuntimeException('hostinger_reconciliation_required');
                $result=json_decode((string)$prior['result'],true);
                if (($result['action']??null)!=='recover' || ($result['unit_id']??null)!==$unitId)
                    throw new RuntimeException('hostinger_idempotency_conflict');
                return ['duplicate'=>true,'result'=>$result];
            }
        }
        $link=hsQuery($pdo,'SELECT * FROM hostinger_catalog_links WHERE store_id=? AND channel_id=? AND inventory_unit_id=?',
            [$store,$channel,$unitId])->fetch();
        $op=hsQuery($pdo,"SELECT * FROM hostinger_sync_operations WHERE direction='outbound' AND inventory_unit_id=? AND state='uncertain' ORDER BY id DESC LIMIT 1",[$unitId])->fetch();
        $unit=hsQuery($pdo,'SELECT status FROM inventory_units WHERE id=?',[$unitId])->fetch();
        $attached=($link['attached_images']??null)===null ? [] : json_decode((string)$link['attached_images'],true);
        $saved=$op?json_decode((string)$op['result'],true):null;
        $plan=is_array($saved)?($saved['plan']??null):null;
        if (!$link || $link['ownership']!=='outbound' || $link['state']!=='uncertain' ||
            empty($link['product_id']) || !empty($link['variant_id']) || !empty($link['last_synced_at']) ||
            !is_array($attached) || count($attached)!==0 || !$op || !is_array($plan) ||
            ($plan['action']??null)!=='create' || (int)($plan['unit_id']??0)!==$unitId ||
            ($plan['store_id']??null)!==$store || ($plan['channel_id']??null)!==$channel ||
            !empty($plan['product_id']) || !$unit || !in_array($unit['status'],['active','live'],true))
            throw new RuntimeException('hostinger_reconciliation_required');
        $remote=$api($store,'GET','/products?product_ids='.rawurlencode($link['product_id']).'&include%5B%5D=variants&include%5B%5D=media');
        $products=$remote['data']??[];
        $product=$products[0]??[];
        $variants=$product['variants']??[];
        $variant=$variants[0]??[];
        $prices=$variant['prices']??[];
        if (count($products)!==1 || ($product['id']??null)!==$link['product_id'] ||
            ($product['type']??null)!=='physical' || ($product['title']??null)!==($plan['product']['name']??null) ||
            ($product['status']??null)!=='published' || !empty($product['media']) ||
            count($variants)!==1 || !is_string($variant['id']??null) ||
            !preg_match('/^variant_[A-Za-z0-9_-]{1,120}$/D',$variant['id']) ||
            !empty($variant['sku']) || !empty($variant['manage_inventory']) ||
            (int)($variant['inventory_quantity']??-1)!==0 || count($prices)!==1 ||
            (int)($prices[0]['amount']??-1)!==(int)($plan['product']['price']??-2) ||
            strtolower((string)($prices[0]['currency_code']??''))!==strtolower((string)($plan['product']['currency']??'')))
            throw new RuntimeException('hostinger_remote_shape_conflict');
        $orders=$api($store,'GET','/orders?page=1');
        if (!isset($orders['meta']['total']) || (int)$orders['meta']['total']!==0 ||
            ($orders['data']??null)!==[]) throw new RuntimeException('hostinger_remote_sale_review_required');
        $result=['ok'=>true,'action'=>'recover','unit_id'=>$unitId,'product_id'=>$link['product_id'],
            'variant_id'=>$variant['id'],'source_operation_id'=>(int)$op['id']];
        if ($dry) return ['dry_run'=>true,'ready'=>true,'review'=>$result,'remote_requests'=>'read_only'];
        $pdo->beginTransaction();
        $current=hsQuery($pdo,'SELECT state,product_id,variant_id FROM hostinger_catalog_links WHERE id=? FOR UPDATE',[$link['id']])->fetch();
        $operation=hsQuery($pdo,'SELECT state FROM hostinger_sync_operations WHERE id=? FOR UPDATE',[$op['id']])->fetch();
        if (!$current || $current['state']!=='uncertain' || $current['product_id']!==$link['product_id'] ||
            $current['variant_id'] || !$operation || $operation['state']!=='uncertain')
            throw new RuntimeException('hostinger_reconciliation_required');
        hsQuery($pdo,"UPDATE hostinger_catalog_links SET variant_id=?,state='linked' WHERE id=?",[$variant['id'],$link['id']]);
        hsQuery($pdo,"UPDATE hostinger_sync_operations SET state='reconciled' WHERE id=?",[$op['id']]);
        hsQuery($pdo,"INSERT INTO hostinger_sync_operations (request_key,direction,payload_hash,inventory_unit_id,state,result)
            VALUES (?,'outbound',?,?,'complete',?)",[$key,hash('sha256',json_encode($result,JSON_THROW_ON_ERROR)),
            $unitId,json_encode($result,JSON_THROW_ON_ERROR)]);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        if (!$dry) hsQuery($pdo,'SELECT RELEASE_LOCK(?)',[$lock]);
    }
}
function hsOutbound(PDO $pdo, int $unitId, array $input, ?callable $api = null): array {
    $api ??= 'hsApi';
    if (array_diff(array_keys($input), ['action','dry_run','idempotency_key','confirm_create','catalog_digest',
        'confirm_link','confirm_reconcile','verification_ref','product_id','variant_id','image_limit'])) throw new RuntimeException('hostinger_invalid_request');
    $action = $input['action'] ?? 'update';
    if (!in_array($action, ['create','update','link','recover'], true) || (isset($input['dry_run']) && !is_bool($input['dry_run']))) throw new RuntimeException('hostinger_invalid_request');
    $imageLimit=$input['image_limit']??null;
    if ($imageLimit!==null && (!is_int($imageLimit) || $imageLimit<0 || $imageLimit>4))
        throw new RuntimeException('hostinger_invalid_request');
    $dry = $input['dry_run'] ?? true;
    // The public route addresses one unit, and production apply is additionally
    // restricted to exactly the selected unit. Never make a bulk publisher here.
    if (!$dry && (getenv('HOSTINGER_CATALOG_APPLY') ?: '') !== '1') {
        try { if (hsEnv('HOSTINGER_CATALOG_APPLY') !== '1') throw new RuntimeException('hostinger_configuration_missing'); }
        catch (RuntimeException $e) { return ['dry_run'=>false,'enabled'=>false,'error'=>'hostinger_live_writes_disabled','remote_requests'=>0]; }
    }
    if (!$dry && (string)$unitId !== hsEnv('HOSTINGER_CATALOG_UNIT_ID')) {
        try { $batch=hsEnv('HOSTINGER_CATALOG_BATCH_APPLY'); }
        catch (RuntimeException $e) { $batch='0'; }
        if ($batch!=='1') throw new RuntimeException('hostinger_unit_not_enabled');
    }
    $config = hsConfig();
    if ($action==='link') return hsLinkExisting($pdo,$unitId,$input,$config,$api,$dry);
    if ($action==='recover') return hsRecoverKnownCreate($pdo,$unitId,$input,$config,$api,$dry);
    if ($dry) {
        $plan=hsPlan($pdo,$unitId,$action,$config);
        if ($imageLimit!==null) {
            $link=hsQuery($pdo,'SELECT attached_images FROM hostinger_catalog_links WHERE store_id=? AND channel_id=? AND inventory_unit_id=?',
                [$config[0],$config[1],$unitId])->fetch();
            $attached=json_decode((string)($link['attached_images']??'[]'),true) ?: [];
            $plan['images']=hsPendingImages($plan,$attached,$imageLimit);
        }
        if ($action==='create') {
            $catalog=hsRemoteCatalog($api,$config[0],$plan['variant']['sku']);
            return ['dry_run'=>true,'plan'=>$plan,'review'=>$catalog,'remote_requests'=>'read_only'];
        }
        return ['dry_run'=>true,'plan'=>$plan,'remote_requests'=>0];
    }
    $key = $input['idempotency_key'] ?? '';
    if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $key)) throw new RuntimeException('hostinger_idempotency_key_required');
    hsEnv('HOSTINGER_ECOMMERCE_API_KEY');
    [$store,$channel] = $config;
    $lock = 'hs:'.substr(hash('sha256', $store.':'.$unitId),0,48);
    if ((int)hsQuery($pdo,'SELECT GET_LOCK(?,0)',[$lock])->fetchColumn() !== 1) throw new RuntimeException('hostinger_sync_busy');
    $operationId = null;
    try {
        $hash = hash('sha256',json_encode([$config,$unitId,$action,$imageLimit],JSON_THROW_ON_ERROR));
        $op = hsQuery($pdo,'SELECT * FROM hostinger_sync_operations WHERE direction=? AND request_key=?',['outbound',$key])->fetch();
        if ($op) {
            if (!hash_equals($op['payload_hash'],$hash)) throw new RuntimeException('hostinger_idempotency_conflict');
            if ($op['state'] === 'complete') return ['duplicate'=>true, 'result'=>json_decode($op['result'],true)];
            throw new RuntimeException('hostinger_reconciliation_required');
        }
        $plan = hsPlan($pdo,$unitId,$action,$config);
        if ($action==='create') {
            if (($input['confirm_create']??false)!==true ||
                !is_string($input['catalog_digest']??null) ||
                !preg_match('/^[a-f0-9]{64}$/D',$input['catalog_digest']))
                throw new RuntimeException('hostinger_create_review_required');
            $catalog=hsRemoteCatalog($api,$store,$plan['variant']['sku']);
            if (!hash_equals($catalog['catalog_digest'],$input['catalog_digest']) ||
                $catalog['exact_sku_candidates'])
                throw new RuntimeException('hostinger_create_review_required');
        }
        $link = hsQuery($pdo,'SELECT * FROM hostinger_catalog_links WHERE store_id=? AND channel_id=? AND inventory_unit_id=?',[$store,$channel,$unitId])->fetch();
        if ($link && in_array($link['state'],['running','uncertain'],true)) {
            $stale=$link['state']==='uncertain' ||
                (int)hsQuery($pdo,'SELECT TIMESTAMPDIFF(MINUTE,updated_at,NOW())>=10 FROM hostinger_catalog_links WHERE id=?',[$link['id']])->fetchColumn()===1;
            if (!($action==='update' && $stale && $link['product_id'] && $link['variant_id'])) throw new RuntimeException('hostinger_reconciliation_required');
        }
        if ($imageLimit!==null) {
            $attached=json_decode((string)($link['attached_images']??'[]'),true) ?: [];
            $plan['images']=hsPendingImages($plan,$attached,$imageLimit);
        }
        hsQuery($pdo,'INSERT INTO hostinger_sync_operations (request_key,direction,payload_hash,inventory_unit_id,state,result) VALUES (?,?,?,?,?,?)',[$key,'outbound',$hash,$unitId,'running',json_encode(['plan'=>$plan],JSON_THROW_ON_ERROR)]);
        $operationId = (int)$pdo->lastInsertId();
        hsQuery($pdo,'INSERT INTO hostinger_catalog_links (store_id,channel_id,inventory_unit_id,state) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE state=VALUES(state)',[$store,$channel,$unitId,'running']);
        $productId = $plan['product_id'];
        if ($action === 'create') {
            $answer = $api($store,'POST','/products/physical',$plan['product']);
            $productId = $answer['product']['id'] ?? null;
            if (!is_string($productId) || !preg_match('/^prod_[A-Za-z0-9_-]{1,120}$/D',$productId)) throw new RuntimeException('hostinger_remote_failure');
            // Save the returned identity before making any further remote writes.
            hsQuery($pdo,'UPDATE hostinger_catalog_links SET product_id=? WHERE store_id=? AND channel_id=? AND inventory_unit_id=?',[$productId,$store,$channel,$unitId]);
        }
        $path = '/products/'.rawurlencode((string)$productId);
        {
            $remote = $api($store,'GET','/products?product_ids='.rawurlencode((string)$productId).'&include%5B%5D=variants&include%5B%5D=media');
            $products = $remote['data'] ?? [];
            if (count($products) !== 1 || ($products[0]['id'] ?? '') !== $productId || ($products[0]['type'] ?? '') !== 'physical') throw new RuntimeException('hostinger_remote_shape_conflict');
            $variants = $products[0]['variants'] ?? [];
            // Never guess a variant by SKU or mutate unrelated multi-variant products.
            if (count($variants) !== 1 || empty($variants[0]['id'])) throw new RuntimeException('hostinger_remote_shape_conflict');
            if ($action === 'update' && $link['variant_id'] && $link['variant_id'] !== $variants[0]['id']) throw new RuntimeException('hostinger_remote_shape_conflict');
            $prices = $variants[0]['prices'] ?? [];
            if (count($prices) !== 1 || strtolower($prices[0]['currency_code'] ?? '') !== $plan['variant']['prices'][0]['currency']) throw new RuntimeException('hostinger_remote_shape_conflict');
            $variant = $plan['variant']; $variant['variant_id'] = $variants[0]['id'];
            // Preserve an existing sale price rather than silently discarding it.
            if (($prices[0]['sale_amount'] ?? null) !== null) {
                if ($prices[0]['sale_amount'] >= $variant['prices'][0]['amount']) throw new RuntimeException('hostinger_remote_shape_conflict');
                $variant['prices'][0]['sale_amount'] = $prices[0]['sale_amount'];
            }
            $fresh=hsQuery($pdo,'SELECT * FROM inventory_units WHERE id=?',[$unitId])->fetch();
            if ($fresh) { [$freshPrice,$freshCurrency]=hsUnitPrice($fresh); }
            if (!$fresh || (int)$fresh['qty_on_hand'] !== $plan['variant']['inventory_quantity'] ||
                $freshPrice !== $plan['variant']['prices'][0]['amount'] || strtolower($freshCurrency) !== $plan['variant']['prices'][0]['currency'] ||
                ($action === 'update' && in_array($fresh['status'],['active','live'],true) !== ($plan['product']['status']==='published')) ||
                ($action === 'create' && !in_array($fresh['status'], ['active','live'], true))) throw new RuntimeException('hostinger_inventory_changed');
            if ((int)$variants[0]['inventory_quantity'] < $plan['variant']['inventory_quantity']) {
                // The one-unit test store has never had an order. Once any order
                // exists, do not mistake an unimported sale for a staff restock.
                $orders=$api($store,'GET','/orders?page=1');
                if (!isset($orders['meta']['total']) || (int)$orders['meta']['total']!==0 ||
                    ($orders['data']??null)!==[])
                    throw new RuntimeException('hostinger_remote_sale_review_required');
            }
            $api($store,'PATCH',$path.'/variants/batch',['variants'=>[$variant]]);
            if ($action === 'update') $api($store,'PATCH',$path,$plan['product']);
            $attached = json_decode((string)($link['attached_images'] ?? '[]'),true) ?: [];
            foreach ($plan['images'] as $url) if (!in_array($url,$attached,true)) {
                $api($store,'POST',$path.'/images',['image_url'=>$url]);
                $attached[] = $url;
                hsQuery($pdo,'UPDATE hostinger_catalog_links SET attached_images=? WHERE store_id=? AND channel_id=? AND inventory_unit_id=?',[json_encode($attached,JSON_THROW_ON_ERROR),$store,$channel,$unitId]);
            }
            hsQuery($pdo,'UPDATE hostinger_catalog_links SET variant_id=? WHERE store_id=? AND channel_id=? AND inventory_unit_id=?',[$variants[0]['id'],$store,$channel,$unitId]);
            if (!empty($plan['collection_pending'])) {
                $changes=['add'=>[['id'=>$plan['collection_id']]]];
                $old=$link['collection_id'] ?? null;
                if (is_string($old) && $old!=='' && $old!==$plan['collection_id']) $changes['remove']=[['id'=>$old]];
                $api($store,'PATCH',$path,['collection_changes'=>$changes]);
                hsQuery($pdo,'UPDATE hostinger_catalog_links SET collection_id=? WHERE store_id=? AND channel_id=? AND inventory_unit_id=?',[$plan['collection_id'],$store,$channel,$unitId]);
            }
            $check=$api($store,'GET','/products?product_ids='.rawurlencode((string)$productId).'&include%5B%5D=variants&include%5B%5D=media');
            $confirmed=$check['data'][0]??[];
            $confirmedVariant=$confirmed['variants'][0]??[];
            $confirmedPrice=$confirmedVariant['prices'][0]??[];
            if (($confirmed['id']??null)!==$productId || count($confirmed['variants']??[])!==1 ||
                ($confirmedVariant['id']??null)!==$variants[0]['id'] ||
                ($confirmedVariant['sku']??null)!==$variant['sku'] ||
                empty($confirmedVariant['manage_inventory']) ||
                (int)($confirmedVariant['inventory_quantity']??-1)!==$variant['inventory_quantity'] ||
                (int)($confirmedPrice['amount']??-1)!==$variant['prices'][0]['amount'] ||
                strtolower((string)($confirmedPrice['currency_code']??''))!==$variant['prices'][0]['currency'])
                throw new RuntimeException('hostinger_verification_required');
        }
        $result = ['ok'=>true,'action'=>$action,'unit_id'=>$unitId,'product_id'=>$productId];
        $pdo->beginTransaction();
        hsQuery($pdo,'UPDATE hostinger_catalog_links SET state=?,last_synced_at=NOW(6) WHERE store_id=? AND channel_id=? AND inventory_unit_id=?',['synced',$store,$channel,$unitId]);
        hsQuery($pdo,'UPDATE hostinger_sync_operations SET state=?,result=? WHERE id=?',['complete',json_encode($result,JSON_THROW_ON_ERROR),$operationId]);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($operationId !== null) {
            hsQuery($pdo,'UPDATE hostinger_sync_operations SET state=? WHERE id=?',['uncertain',$operationId]);
            hsQuery($pdo,'UPDATE hostinger_catalog_links SET state=? WHERE store_id=? AND channel_id=? AND inventory_unit_id=?',['uncertain',$store,$channel,$unitId]);
        }
        throw $e;
    } finally { hsQuery($pdo,'SELECT RELEASE_LOCK(?)',[$lock]); }
}
