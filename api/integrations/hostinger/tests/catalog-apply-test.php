<?php
declare(strict_types=1);
// Run after catalog.php is concatenated on the MariaDB host. No provider calls.
if (!function_exists('hsOutbound')) require dirname(__DIR__).'/catalog.php';
function mediaRows(PDO $pdo,int $id): array {
    return $id===1?[['url'=>'https://example.com/one.jpg'],['url'=>'https://example.com/two.jpg']]:[];
}
$cfg=require getenv('SMART_DB_CONFIG') ?: '/home/dbuser/domains/api.example.com/private/smart-db.php';
$pdo=new PDO('mysql:host='.$cfg['host'].';dbname='.$cfg['database'].';charset=utf8mb4',
    $cfg['user'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_PERSISTENT=>false]);
$pdo->exec("CREATE TEMPORARY TABLE inventory_units (id BIGINT UNSIGNED PRIMARY KEY,title VARCHAR(500),description_html TEXT,
    price_minor BIGINT,currency CHAR(3),qty_on_hand INT,status VARCHAR(80),sku VARCHAR(128)) ENGINE=InnoDB");
$pdo->exec("CREATE TEMPORARY TABLE hostinger_catalog_links (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    store_id VARCHAR(128),channel_id VARCHAR(128),inventory_unit_id BIGINT UNSIGNED,product_id VARCHAR(128),
    variant_id VARCHAR(128),ownership VARCHAR(16) NOT NULL DEFAULT 'outbound',state VARCHAR(32),
    attached_images JSON,collection_id VARCHAR(64) NULL,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,last_synced_at DATETIME(6),UNIQUE KEY uq_channel_unit(store_id,channel_id,inventory_unit_id),
    UNIQUE KEY uq_store_product(store_id,product_id)) ENGINE=InnoDB");
$pdo->exec("CREATE TEMPORARY TABLE hostinger_sync_operations (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_key VARCHAR(128),direction VARCHAR(16),payload_hash CHAR(64),inventory_unit_id BIGINT UNSIGNED,
    state VARCHAR(32),result JSON,UNIQUE KEY uq_request(direction,request_key)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO inventory_units VALUES (1,'Fixture unit','Test only',500,'USD',2,'active','SKU-FIXTURE'),
    (2,'Lost-response fixture','Test only',500,'USD',1,'active','SKU-SECOND'),
    (3,'Manual-link fixture','Test only',500,'USD',1,'active','SKU-MANUAL'),
    (4,'Mapping-conflict fixture','Test only',500,'USD',1,'active','SKU-OTHER'),
    (5,'Existing live listing','Test only',500,'USD',1,'live','SKU-LIVE'),
    (6,'Underpriced fixture','Test only',100,'USD',1,'active','SKU-LOW')");
$pdo->exec("CREATE TEMPORARY TABLE category_map (ebay_category_id VARCHAR(32) PRIMARY KEY,hostinger_collection_id VARCHAR(64)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO category_map VALUES ('170083','pcol_fixture_components'),('16204','pcol_fixture_printer')");
$pdo->exec("ALTER TABLE inventory_units ADD COLUMN category_id VARCHAR(32) NULL");
$pdo->exec("UPDATE inventory_units SET category_id='170083' WHERE id=1");
$pdo->exec("UPDATE inventory_units SET category_id='999999' WHERE id=2");
$pdo->exec("ALTER TABLE inventory_units ADD COLUMN source VARCHAR(32), ADD COLUMN source_item_id VARCHAR(128),
    ADD COLUMN ebay_item_id VARCHAR(128), ADD COLUMN source_payload LONGTEXT");
$mediaSource=json_encode(['kind'=>'ebay_trading_listing','item_id'=>'item-fixture',
    'image_urls'=>['https://i.ebayimg.com/images/fixture.jpg']],JSON_THROW_ON_ERROR);
hsQuery($pdo,'UPDATE inventory_units SET source=?,source_item_id=?,ebay_item_id=?,source_payload=? WHERE id=5',
    ['ebay','item-fixture','item-fixture',$mediaSource]);
hsQuery($pdo,'UPDATE inventory_units SET source=?,source_item_id=?,ebay_item_id=?,source_payload=? WHERE id=6',
    ['ebay','item-fixture','different-item',$mediaSource]);
putenv('HOSTINGER_ECOMMERCE_STORE_ID=store_fixture');
putenv('HOSTINGER_ECOMMERCE_SALES_CHANNEL_ID=scha_fixture');
putenv('HOSTINGER_ECOMMERCE_API_KEY=fixture-not-a-real-token');
putenv('HOSTINGER_CATALOG_APPLY=1');
putenv('HOSTINGER_CATALOG_UNIT_ID=1');
putenv('HOSTINGER_CATALOG_BATCH_APPLY=0');
$requests=[];
$remote=['id'=>'prod_fixture','type'=>'physical','variants'=>[[
    'id'=>'variant_fixture','sku'=>'','inventory_quantity'=>0,'manage_inventory'=>false,
    'prices'=>[['amount'=>500,'currency_code'=>'usd','sale_amount'=>null]]]],'media'=>[]];
$api=function(string $store,string $method,string $path,?array $payload=null) use (&$requests,&$remote): array {
    $requests[]=$method.' '.$path;
    if ($method==='GET' && $path==='/orders?page=1') return ['data'=>[],'meta'=>['total'=>0]];
    if ($method==='GET' && str_contains($path,'page=')) return ['data'=>[[
        'id'=>'prod_other','variants'=>[['id'=>'variant_other','sku'=>'OTHER']]]],'meta'=>['total'=>1]];
    if ($method==='POST' && $path==='/products/physical') return ['product'=>['id'=>'prod_fixture']];
    if ($method==='GET' && str_contains($path,'product_ids=')) return ['data'=>[$remote]];
    if ($method==='PATCH' && str_contains($path,'variants/batch')) {
        $remote['variants'][0]=array_merge($remote['variants'][0],$payload['variants'][0]);
        $remote['variants'][0]['prices'][0]['currency_code']='usd';
        return ['data'=>[]];
    }
    if ($method==='POST' && str_contains($path,'/images')) return ['data'=>[]];
    if ($method==='PATCH' && $path==='/products/prod_fixture') return ['data'=>[]];
    throw new RuntimeException('unexpected fixture request');
};
putenv('HOSTINGER_CATALOG_APPLY=0');
if (hsOutbound($pdo,1,['action'=>'create','dry_run'=>false],$api)['error']!=='hostinger_live_writes_disabled' || $requests)
    throw new RuntimeException('disabled gate sent a provider request');
putenv('HOSTINGER_CATALOG_APPLY=1');
$preview=hsOutbound($pdo,1,['action'=>'create','dry_run'=>true],$api);
if ($preview['review']['remote_products_count']!==1 || !empty($preview['review']['exact_sku_candidates'])) throw new RuntimeException('bad preview');
if ((int)$pdo->query('SELECT COUNT(*) FROM hostinger_sync_operations')->fetchColumn()!==0) throw new RuntimeException('preview wrote state');
$colliding=function(string $store,string $method,string $path,?array $payload=null) use ($api): array {
    if ($method==='GET' && str_contains($path,'page=')) return ['data'=>[[
        'id'=>'prod_other','variants'=>[['id'=>'variant_other','sku'=>'SKU-FIXTURE']]]],'meta'=>['total'=>1]];
    return $api($store,$method,$path,$payload);
};
try { hsOutbound($pdo,1,['action'=>'create','dry_run'=>false,'confirm_create'=>true,
    'catalog_digest'=>$preview['review']['catalog_digest'],'idempotency_key'=>'fixture-collision-123'],$colliding);
    throw new RuntimeException('remote SKU collision ignored');
} catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_create_review_required') throw $e; }
try { hsOutbound($pdo,1,['action'=>'create','dry_run'=>false,'idempotency_key'=>'fixture-create-key-123'], $api); throw new RuntimeException('unreviewed create'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_create_review_required') throw $e; }
$input=['action'=>'create','dry_run'=>false,'confirm_create'=>true,
    'catalog_digest'=>$preview['review']['catalog_digest'],'idempotency_key'=>'fixture-create-key-123','image_limit'=>0];
$result=hsOutbound($pdo,1,$input,$api);
if ($result['product_id']!=='prod_fixture') throw new RuntimeException('create result');
if (hsOutbound($pdo,1,$input,$api)['duplicate']!==true) throw new RuntimeException('create replay');
if (!in_array('PATCH /products/prod_fixture',$requests,true) ||
    hsQuery($pdo,'SELECT collection_id FROM hostinger_catalog_links WHERE inventory_unit_id=1')->fetchColumn()!=='pcol_fixture_components')
    throw new RuntimeException('collection not assigned from category_map');
$plan1=hsPlan($pdo,1,'update',hsConfig());
if ($plan1['collection_pending']!==false || $plan1['collection_id']!=='pcol_fixture_components') throw new RuntimeException('collection pending after assignment');
$plan2=hsPlan($pdo,2,'create',hsConfig());
if ($plan2['collection_id']!==null || $plan2['category_id']!=='999999') throw new RuntimeException('unmapped category not surfaced');
$link=$pdo->query('SELECT product_id,variant_id,attached_images,state FROM hostinger_catalog_links')->fetch();
if ($link['state']!=='synced' || $link['variant_id']!=='variant_fixture' ||
    count(json_decode($link['attached_images']??'[]',true))!==0) throw new RuntimeException('progress not retained');
$imageWrites=count(array_filter($requests,static fn($r)=>str_contains($r,'POST /products/prod_fixture/images')));
hsOutbound($pdo,1,['action'=>'update','dry_run'=>false,'idempotency_key'=>'fixture-image-one-123','image_limit'=>1],$api);
hsOutbound($pdo,1,['action'=>'update','dry_run'=>false,'idempotency_key'=>'fixture-image-two-123','image_limit'=>1],$api);
if (count(array_filter($requests,static fn($r)=>str_contains($r,'POST /products/prod_fixture/images')))!==$imageWrites+2)
    throw new RuntimeException('incremental image attachment');
hsOutbound($pdo,1,['action'=>'update','dry_run'=>false,'idempotency_key'=>'fixture-update-key-123','image_limit'=>1],$api);
if (count(array_filter($requests,static fn($r)=>str_contains($r,'POST /products/prod_fixture/images')))!==$imageWrites+2)
    throw new RuntimeException('duplicate image attachment');
try { hsOutbound($pdo,2,['action'=>'create','dry_run'=>false,'idempotency_key'=>'fixture-second-key-12'],$api); throw new RuntimeException('unscoped unit'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_unit_not_enabled') throw $e; }
$pdo->exec("UPDATE inventory_units SET qty_on_hand=3 WHERE id=1");
$withOrders=function(string $store,string $method,string $path,?array $payload=null) use ($api): array {
    if ($method==='GET' && $path==='/orders?page=1') return ['data'=>[['id'=>'order_fixture']],'meta'=>['total'=>1]];
    return $api($store,$method,$path,$payload);
};
try { hsOutbound($pdo,1,['action'=>'update','dry_run'=>false,'idempotency_key'=>'fixture-stale-key-123'],$withOrders); throw new RuntimeException('remote stock increase'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_remote_sale_review_required') throw $e; }
// A known zero-order test store may accept an explicit staff restock.
$pdo->exec("UPDATE hostinger_catalog_links SET state='synced' WHERE inventory_unit_id=1");
hsOutbound($pdo,1,['action'=>'update','dry_run'=>false,'idempotency_key'=>'fixture-restock-key-123','image_limit'=>0],$api);
if ($remote['variants'][0]['inventory_quantity']!==3) throw new RuntimeException('approved no-order restock failed');
putenv('HOSTINGER_CATALOG_UNIT_ID=2');
$createCalls=0;
$lost=function(string $store,string $method,string $path,?array $payload=null) use (&$createCalls,$api): array {
    if ($method==='POST' && $path==='/products/physical') {
        $createCalls++;
        throw new RuntimeException('simulated_lost_response');
    }
    return $api($store,$method,$path,$payload);
};
$second=hsOutbound($pdo,2,['action'=>'create','dry_run'=>true],$lost);
$retry=['action'=>'create','dry_run'=>false,'confirm_create'=>true,
    'catalog_digest'=>$second['review']['catalog_digest'],'idempotency_key'=>'fixture-lost-key-123'];
try { hsOutbound($pdo,2,$retry,$lost); throw new RuntimeException('lost response ignored'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='simulated_lost_response') throw $e; }
try { hsOutbound($pdo,2,$retry,$lost); throw new RuntimeException('uncertain create retried'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_reconciliation_required') throw $e; }
if ($createCalls!==1 || $pdo->query("SELECT state FROM hostinger_catalog_links WHERE inventory_unit_id=2")->fetchColumn()!=='uncertain')
    throw new RuntimeException('uncertain state not retained');
putenv('HOSTINGER_CATALOG_UNIT_ID=3');
$manual=function(string $store,string $method,string $path,?array $payload=null) use ($api): array {
    if ($method==='GET' && str_contains($path,'product_ids=prod_manual')) {
        $variant=['id'=>'variant_manual','sku'=>'remote-different-sku','inventory_quantity'=>0,
            'manage_inventory'=>false,'prices'=>[['amount'=>500,'currency_code'=>'usd']]];
        return ['data'=>[['id'=>'prod_manual','type'=>'physical','variants'=>[$variant]]]];
    }
    return $api($store,$method,$path,$payload);
};
$link=['action'=>'link','product_id'=>'prod_manual','variant_id'=>'variant_manual'];
$linkPreview=hsOutbound($pdo,3,$link,$manual);
if ($linkPreview['review']['remote_sku']!=='remote-different-sku' ||
    (int)$pdo->query('SELECT COUNT(*) FROM hostinger_catalog_links WHERE inventory_unit_id=3')->fetchColumn()!==0)
    throw new RuntimeException('link preview side effect');
try { hsOutbound($pdo,3,[...$link,'dry_run'=>false],$manual); throw new RuntimeException('unverified link'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_link_verification_required') throw $e; }
$linkInput=[...$link,'dry_run'=>false,'confirm_link'=>true,'verification_ref'=>'staff-review-fixture',
    'idempotency_key'=>'fixture-link-key-123'];
if (hsOutbound($pdo,3,$linkInput,$manual)['product_id']!=='prod_manual' ||
    hsOutbound($pdo,3,$linkInput,$manual)['result']['product_id']!=='prod_manual')
    throw new RuntimeException('link identity not durable');
if ((int)$pdo->query('SELECT qty_on_hand FROM inventory_units WHERE id=3')->fetchColumn()!==1)
    throw new RuntimeException('link changed stock');
putenv('HOSTINGER_CATALOG_UNIT_ID=4');
try { hsOutbound($pdo,4,[...$linkInput,'idempotency_key'=>'fixture-link-other-123'],$manual); throw new RuntimeException('remote double-linked'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_mapping_exists') throw $e; }
if (hsOutbound($pdo,5,['action'=>'create','dry_run'=>true],$api)['plan']['unit_id']!==5)
    throw new RuntimeException('approved live listing was excluded');
if (hsOutbound($pdo,5,['action'=>'create','dry_run'=>true],$api)['plan']['images']!==
    ['https://i.ebayimg.com/images/fixture.jpg']) throw new RuntimeException('verified eBay photos missing');
if (hsOutbound($pdo,6,['action'=>'create','dry_run'=>true],$api)['plan']['images']!==[])
    throw new RuntimeException('unverified source photos assigned');
putenv('HOSTINGER_CATALOG_BATCH_APPLY=1');
try { hsOutbound($pdo,5,['action'=>'create','dry_run'=>false],$api); throw new RuntimeException('batch gate not reached'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_idempotency_key_required') throw $e; }
$liveRemote=['id'=>'prod_live','type'=>'physical','variants'=>[[
    'id'=>'variant_live','sku'=>'','inventory_quantity'=>0,'manage_inventory'=>false,
    'prices'=>[['amount'=>500,'currency_code'=>'usd','sale_amount'=>null]]]],'media'=>[]];
$liveApi=function(string $store,string $method,string $path,?array $payload=null) use (&$liveRemote,$api): array {
    if ($method==='POST' && $path==='/products/physical') return ['product'=>['id'=>'prod_live']];
    if ($method==='GET' && str_contains($path,'product_ids=prod_live')) return ['data'=>[$liveRemote]];
    if ($method==='PATCH' && $path==='/products/prod_live/variants/batch') {
        $liveRemote['variants'][0]=array_merge($liveRemote['variants'][0],$payload['variants'][0]);
        $liveRemote['variants'][0]['prices'][0]['currency_code']='usd';
        return ['data'=>[]];
    }
    return $api($store,$method,$path,$payload);
};
$livePreview=hsOutbound($pdo,5,['action'=>'create','dry_run'=>true,'image_limit'=>0],$liveApi);
$liveResult=hsOutbound($pdo,5,['action'=>'create','dry_run'=>false,'image_limit'=>0,
    'confirm_create'=>true,'catalog_digest'=>$livePreview['review']['catalog_digest'],
    'idempotency_key'=>'fixture-live-create-123'],$liveApi);
if (!$liveResult['ok'] || $liveResult['product_id']!=='prod_live' ||
    hsQuery($pdo,'SELECT state FROM hostinger_catalog_links WHERE inventory_unit_id=5')->fetchColumn()!=='synced')
    throw new RuntimeException('live status create did not complete');
putenv('HOSTINGER_CATALOG_BATCH_APPLY=0');
$legacy=['price_minor'=>null,'currency'=>null,'list_price'=>'34.99',
    'ebay_offer'=>json_encode(['pricingSummary'=>['price'=>['value'=>'34.99','currency'=>'USD']]])];
if (hsUnitPrice($legacy)!==[3499,'USD']) throw new RuntimeException('verified offer price not used');
if (hsUnitPrice([...$legacy,'list_price'=>'35.00'])!==[3500,'USD']) throw new RuntimeException('listing price not authoritative');
if (hsUnitPrice([...$legacy,'price_minor'=>100,'currency'=>'USD'])!==[3499,'USD'])
    throw new RuntimeException('site price placeholder displaced listing price');
if (hsOutbound($pdo,6,['action'=>'create','dry_run'=>true],$api)['plan']['unit_id']!==6)
    throw new RuntimeException('low approved price was blocked');
putenv('HOSTINGER_CATALOG_BATCH_APPLY=1');
$recoverPlan=hsPlan($pdo,6,'create',hsConfig());
hsQuery($pdo,"INSERT INTO hostinger_catalog_links (store_id,channel_id,inventory_unit_id,product_id,state,attached_images)
    VALUES (?,?,?,'prod_recover','uncertain','[]')",['store_fixture','scha_fixture',6]);
hsQuery($pdo,"INSERT INTO hostinger_sync_operations (request_key,direction,payload_hash,inventory_unit_id,state,result)
    VALUES (?,'outbound',?,6,'uncertain',?)",['fixture-uncertain-6',str_repeat('a',64),
    json_encode(['plan'=>$recoverPlan],JSON_THROW_ON_ERROR)]);
$recoverRemote=['id'=>'prod_recover','type'=>'physical','title'=>'Underpriced fixture','status'=>'published',
    'media'=>[],'variants'=>[['id'=>'variant_recover','sku'=>null,'inventory_quantity'=>0,
    'manage_inventory'=>false,'prices'=>[['amount'=>100,'currency_code'=>'usd']]]]];
$recoverWrites=0;
$recoverApi=function(string $store,string $method,string $path,?array $payload=null) use (&$recoverRemote,&$recoverWrites): array {
    if ($method!=='GET') { $recoverWrites++; throw new RuntimeException('recovery wrote provider'); }
    if (str_contains($path,'product_ids=prod_recover')) return ['data'=>[$recoverRemote]];
    if ($path==='/orders?page=1') return ['data'=>[],'meta'=>['total'=>0]];
    throw new RuntimeException('unexpected recovery request');
};
if (hsOutbound($pdo,6,['action'=>'recover','dry_run'=>true],$recoverApi)['ready']!==true ||
    hsQuery($pdo,'SELECT state FROM hostinger_catalog_links WHERE inventory_unit_id=6')->fetchColumn()!=='uncertain')
    throw new RuntimeException('recovery preview changed state');
$recoverRemote['title']='Different product';
try { hsOutbound($pdo,6,['action'=>'recover','dry_run'=>true],$recoverApi); throw new RuntimeException('wrong product accepted'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_remote_shape_conflict') throw $e; }
$recoverRemote['title']='Underpriced fixture';
$recoverInput=['action'=>'recover','dry_run'=>false,'confirm_reconcile'=>true,
    'idempotency_key'=>'fixture-recover-key-123'];
$recovered=hsOutbound($pdo,6,$recoverInput,$recoverApi);
if (!$recovered['ok'] || $recovered['product_id']!=='prod_recover' ||
    hsQuery($pdo,'SELECT state FROM hostinger_catalog_links WHERE inventory_unit_id=6')->fetchColumn()!=='linked' ||
    hsQuery($pdo,"SELECT state FROM hostinger_sync_operations WHERE request_key='fixture-uncertain-6'")->fetchColumn()!=='reconciled' ||
    $recoverWrites!==0) throw new RuntimeException('known remote create not recovered');
if (hsOutbound($pdo,6,$recoverInput,$recoverApi)['duplicate']!==true)
    throw new RuntimeException('recovery idempotency failed');
putenv('HOSTINGER_CATALOG_BATCH_APPLY=0');
$staleLink=hsQuery($pdo,"SELECT id FROM hostinger_catalog_links WHERE inventory_unit_id=1")->fetchColumn();
putenv('HOSTINGER_CATALOG_UNIT_ID=1');
$pdo->exec("UPDATE hostinger_catalog_links SET state='running',updated_at=NOW() WHERE id=".(int)$staleLink);
try { hsOutbound($pdo,1,['action'=>'update','dry_run'=>false,'idempotency_key'=>'fixture-fresh-running-1','image_limit'=>0],$api); throw new RuntimeException('fresh running link was resumed'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_reconciliation_required') throw $e; }
$pdo->exec("UPDATE hostinger_catalog_links SET state='running',updated_at=NOW()-INTERVAL 30 MINUTE WHERE id=".(int)$staleLink);
hsOutbound($pdo,1,['action'=>'update','dry_run'=>false,'idempotency_key'=>'fixture-stale-running-1','image_limit'=>0],$api);
if (hsQuery($pdo,'SELECT state FROM hostinger_catalog_links WHERE id=?',[$staleLink])->fetchColumn()!=='synced')
    throw new RuntimeException('stale running link not resumed');
$pdo->exec("UPDATE inventory_units SET price_minor=900 WHERE id=1");
$racy=function(string $store,string $method,string $path,?array $payload=null) use ($api,$pdo): array {
    if ($method==='GET' && str_contains($path,'product_ids=')) $pdo->exec("UPDATE inventory_units SET price_minor=1200 WHERE id=1");
    return $api($store,$method,$path,$payload);
};
try { hsOutbound($pdo,1,['action'=>'update','dry_run'=>false,'idempotency_key'=>'fixture-price-race-123','image_limit'=>0],$racy); throw new RuntimeException('stale price overwrote newer value'); }
catch (RuntimeException $e) { if ($e->getMessage()!=='hostinger_inventory_changed') throw $e; }
putenv('HOSTINGER_CATALOG_UNIT_ID=1');
echo "MariaDB catalog apply: 34 checks passed; mocked provider; no persistent rows changed\n";
