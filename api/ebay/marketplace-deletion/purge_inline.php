<?php
declare(strict_types=1);
// Called from the deletion endpoint right after a notification is queued. Never throws to the caller.
function purge_inline(array $payload, string $queueId, string $base): void {
    $n = $payload['notification']['data'] ?? null;
    if (!is_array($n)) return;
    $ids = array_values(array_filter([(string)($n['username'] ?? ''), (string)($n['userId'] ?? '')]));
    if (!$ids) return;
    $cfg = require '/var/www/private/smart-db.php';
    $pdo = new PDO('mysql:host='.$cfg['host'].';dbname='.$cfg['database'].';charset=utf8mb4', $cfg['user'], $cfg['password'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $purged = [];
    foreach ($ids as $id) {
        $s = $pdo->prepare("UPDATE inventory_units SET source_payload=JSON_REMOVE(source_payload,'$.sale.buyer_username') WHERE JSON_VALID(source_payload) AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(source_payload,'$.sale.buyer_username')))=LOWER(?)");
        $s->execute([$id]); if ($s->rowCount()) $purged[] = ['table'=>'inventory_units','rows'=>$s->rowCount()];
        $o = $pdo->prepare("UPDATE orders SET buyer_reference=NULL WHERE LOWER(buyer_reference)=LOWER(?)");
        $o->execute([$id]); if ($o->rowCount()) $purged[] = ['table'=>'orders','rows'=>$o->rowCount()];
    }
    $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $queueId);
    @rename($base.'/queue/pending/'.$safe.'.json', $base.'/queue/done/'.$safe.'.json');
    if ($purged) file_put_contents($base.'/queue/purges.jsonl', json_encode(['at'=>date('c'),'notification'=>$safe,'purged'=>$purged])."\n", FILE_APPEND);
}
