<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/PantryError.php';
require_once __DIR__ . '/../src/HttpClient.php';
require_once __DIR__ . '/../src/QueryBuilder.php';
require_once __DIR__ . '/../src/AuthClient.php';
require_once __DIR__ . '/../src/StorageClient.php';
require_once __DIR__ . '/../src/RealtimeChannel.php';
require_once __DIR__ . '/../src/PantryClient.php';

use Pantry\PantryClient;
use Pantry\PantryError;

$failures = 0;
function check(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "ok - {$label}\n";
    } else {
        $failures++;
        echo "FAIL - {$label}\n";
    }
}

function envelope($data, int $status = 200): string
{
    return json_encode(['request_id' => 'r1', 'status' => 'success', 'data' => $data], JSON_THROW_ON_ERROR);
}

function clientWith(callable $handler, array $extra = []): PantryClient
{
    $options = array_merge(['transport' => $handler], $extra);
    return PantryClient::create('https://h/v1/projects/prj_1', 'key_anon', $options);
}

// select + filters
$seenUrl = '';
$client = clientWith(function ($method, $url, $headers, $body) use (&$seenUrl) {
    $seenUrl = $url;
    return [200, envelope(['items' => [['_id' => 'rec_1', 'title' => 'hi']], 'total' => 1, 'limit' => 5, 'offset' => 0])];
});
$rows = $client->from('tasks')->eq('done', false)->limit(5)->execute();
check(count($rows) === 1 && $rows[0]['_id'] === 'rec_1', 'select returns rows');
check(strpos($seenUrl, 'limit=5') !== false, 'select sends limit');
parse_str(parse_url($seenUrl, PHP_URL_QUERY) ?? '', $qs);
$filter = json_decode($qs['filter'] ?? '', true);
check(($filter['conditions'][0]['field'] ?? null) === 'done' && ($filter['conditions'][0]['value'] ?? null) === false, 'select sends filter JSON');

// insert uses POST
$method = '';
$client = PantryClient::service('https://h/v1/projects/prj_1', 'key_service', [
    'transport' => function ($m, $u, $h, $b) use (&$method) {
        $method = $m;
        return [201, envelope(['_id' => 'rec_9', 'title' => 'x'])];
    },
]);
$rows = $client->from('tasks')->insert(['title' => 'x'])->execute();
check($method === 'POST' && ($rows[0]['_id'] ?? null) === 'rec_9', 'insert uses POST');

// insert with a list POSTs each row in order
$bodies = [];
$client = PantryClient::service('https://h/v1/projects/prj_1', 'key_service', [
    'transport' => function ($m, $u, $h, $b) use (&$bodies) {
        $row = json_decode((string)$b, true);
        $bodies[] = $row;
        return [201, envelope(['_id' => 'rec_' . $row['title'], 'title' => $row['title']])];
    },
]);
$rows = $client->from('tasks')->insert([['title' => 'a'], ['title' => 'b']])->execute();
check($bodies === [['title' => 'a'], ['title' => 'b']] && ($rows[1]['_id'] ?? null) === 'rec_b', 'insert list POSTs each row');

// count returns the envelope total, not the page size
$client = clientWith(fn() => [200, envelope(['items' => [['_id' => 'rec_1'], ['_id' => 'rec_2']], 'total' => 42, 'limit' => 2, 'offset' => 0])]);
check($client->from('tasks')->limit(2)->executeCount() === 42, 'executeCount returns envelope total');
$list = $client->from('tasks')->limit(2)->executeList();
check(($list['total'] ?? null) === 42 && count($list['items'] ?? []) === 2, 'executeList returns full envelope');

// no fake upsert: the API has no upsert endpoint
check(!method_exists(Pantry\QueryBuilder::class, 'upsert'), 'no upsert method');

// or() flips the filter group
$seenUrl = '';
$client = clientWith(function ($method, $url, $headers, $body) use (&$seenUrl) {
    $seenUrl = $url;
    return [200, envelope(['items' => [], 'total' => 0, 'limit' => 25, 'offset' => 0])];
});
$client->from('tasks')->eq('done', false)->eq('title', 'x')->or()->execute();
parse_str(parse_url($seenUrl, PHP_URL_QUERY) ?? '', $qs);
$filter = json_decode($qs['filter'] ?? '', true);
check(($filter['op'] ?? null) === 'or' && count($filter['conditions'] ?? []) === 2, 'or() flips filter group to OR');

// schema + permissions methods
$calls = [];
$client = PantryClient::service('https://h/v1/projects/prj_1', 'key_service', [
    'transport' => function ($m, $u, $h, $b) use (&$calls) {
        $calls[] = [$m, $u, $b !== null && $b !== '' ? json_decode((string)$b, true) : null];
        if ($m === 'GET' && str_ends_with($u, '/collections')) {
            return [200, envelope(['items' => [['id' => 'col_1', 'name' => 'tasks', 'fields' => []]], 'total' => 1, 'limit' => 1, 'offset' => 0])];
        }
        if ($m === 'GET' && str_ends_with($u, '/permissions')) {
            return [200, envelope(['items' => [['subject_type' => 'anon', 'subject_id' => '*', 'actions' => ['read']]], 'total' => 1, 'limit' => 1, 'offset' => 0])];
        }
        return [201, envelope(['id' => 'col_1', 'name' => 'tasks'])];
    },
]);
check(($client->listCollections()[0]['name'] ?? null) === 'tasks', 'listCollections unwraps items');
$client->createCollection('tasks', [['name' => 'title', 'type' => 'string', 'required' => true]]);
check($calls[1][0] === 'POST' && ($calls[1][2]['name'] ?? null) === 'tasks', 'createCollection POSTs name+fields');
$client->addField('tasks', ['name' => 'done', 'type' => 'boolean']);
check(strpos($calls[2][1], '/collections/tasks/fields') !== false, 'addField hits fields path');
$client->deleteCollection('tasks');
check($calls[3][0] === 'DELETE', 'deleteCollection uses DELETE');
check(($client->listPermissions('tasks')[0]['subject_type'] ?? null) === 'anon', 'listPermissions unwraps items');
$client->setPermissions('tasks', ['subject_type' => 'anon', 'actions' => ['read']]);
check($calls[5][0] === 'PUT' && ($calls[5][2]['subject_id'] ?? null) === '*', 'setPermissions defaults subject_id to *');
$client->deletePermissions('tasks', 'anon');
check($calls[6][0] === 'DELETE' && ($calls[6][2]['subject_id'] ?? null) === '*', 'deletePermissions defaults subject_id to *');

// error envelope
$client = clientWith(fn() => [403, json_encode(['request_id' => 'r5', 'status' => 'error', 'error' => ['code' => 'forbidden', 'message' => 'no']])]);
try {
    $client->from('tasks')->select()->execute();
    check(false, 'error envelope throws');
} catch (PantryError $e) {
    check($e->status === 403 && $e->code() === 'forbidden', 'error envelope throws PantryError');
}

// signIn emits onToken
$seenBody = null;
$tokens = [];
$client = clientWith(function ($m, $u, $h, $b) use (&$seenBody) {
    $seenBody = $b;
    return [200, envelope(['user' => ['id' => 'eu_1'], 'access_token' => 'tok', 'refresh_token' => 'ref'])];
}, ['onToken' => function ($p) use (&$tokens) { $tokens[] = $p; }]);
$payload = $client->auth->signIn('a@example.com', 'password-123');
check(($payload['access_token'] ?? null) === 'tok', 'signIn returns tokens');
check(($tokens[0]['accessToken'] ?? null) === 'tok', 'signIn emits onToken');
check(strpos((string)$seenBody, 'a@example.com') !== false, 'signIn sends email');

// sql() service only
$client = PantryClient::service('https://h/v1/projects/prj_1', 'key_service', [
    'transport' => fn() => [200, envelope(['columns' => ['_id'], 'rows' => [['_id' => 'rec_1']], 'total' => 1])],
]);
$res = $client->sql('SELECT _id FROM c_tasks');
check(($res['columns'][0] ?? null) === '_id', 'sql runs on service client');

$calls = 0;
$anon = clientWith(function () use (&$calls) {
    $calls++;
    return [200, envelope([])];
});
try {
    $anon->sql('SELECT 1 AS ok');
    check(false, 'sql refuses anon client locally');
} catch (RuntimeException $e) {
    check($calls === 0, 'sql refuses anon client locally');
}

// storage upload path
$seenUrl = '';
$client = clientWith(function ($m, $u, $h, $b) use (&$seenUrl) {
    $seenUrl = $u;
    return [201, envelope(['bucket' => 'assets', 'path' => 'img/logo.png'])];
});
$client->storage->from('assets')->upload('img/logo.png', 'bytes', 'image/png');
check(strpos($seenUrl, '/storage/buckets/assets/objects/img/logo.png') !== false, 'storage upload hits object path');

if ($failures > 0) {
    fwrite(STDERR, "{$failures} failure(s)\n");
    exit(1);
}
echo "all tests passed\n";
