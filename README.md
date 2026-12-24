# pantry/sdk (PHP)

Official PHP client for Pantry projects (database, auth, storage, realtime).
No Composer dependencies — PHP 8.0+ standard library only (streams).

## Install

```bash
composer require pantry/sdk
# or, from a checkout: add packages/pantry-php to your autoloader (PSR-4 Pantry\).
```

## Quickstart

```php
<?php
use Pantry\PantryClient;

$client = PantryClient::create('https://pantry.example.com/v1/projects/prj_…', ANON_KEY);

$rows = $client->from('tasks')->eq('done', false)->order('title')->limit(10)->execute();
$client->from('tasks')->insert(['title' => 'Ship SDK'])->execute();

$payload = $client->auth->signIn('a@example.com', 'password-123');
$obj = $client->storage->from('assets')->upload('img/logo.png', $bytes, 'image/png');

$admin = PantryClient::service(PROJECT_URL, SERVICE_KEY);
$admin->sql('SELECT _id, title FROM c_tasks LIMIT 10');
```

## Notes

- Rows and payloads are plain PHP arrays. Errors throw `PantryError`
  (`$e->status`, `$e->code()`, `$e->requestId`).
- `in`/`is` are reserved words in PHP, so the builder spells them
  `inList()` / `isVal()` (plus `isNot()`).
- `update()`/`delete()` with filters resolve matching rows then PATCH/DELETE
  one by one — the API has no bulk mutation (same as the JS SDK).
- `sql()` refuses locally on the anon client (service key only).
- Realtime is SSE: `$client->channel('tasks')->on('INSERT', 'tasks', $cb)->subscribe()`
  blocks until the stream closes.

See the JS SDK README (`packages/pantry-js/README.md`) for the full contract.
