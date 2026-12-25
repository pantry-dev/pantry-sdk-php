# pantry/sdk (PHP)

Official PHP client for Pantry projects (database, auth, storage, realtime).
No Composer dependencies — PHP 8.0+ standard library only (streams).

## Project URL

URL project berbentuk:

```text
https://pantry.example.com/v1/projects/<projectID>
```

Bisa juga origin telanjang dengan opsi `projectID` di konfigurasi.

## Dua jenis client

- `PantryClient::create($url, $anonKey)` untuk aplikasi publik. Anon key boleh
  terekspos; policy server tetap menentukan akses.
- `PantryClient::service($url, $serviceKey)` hanya untuk server tepercaya.
  Service key melewati policy dan membuka `sql()`.
  Jangan pernah dikirim ke browser/mobile publik/repo.

Token end-user: teruskan lewat opsi `accessToken` (string atau callable), atau
panggil `$client->auth->refresh($refreshToken)`. Callback `onToken` menerima
`['accessToken', 'refreshToken', 'user']` setelah sign-in/sign-up/refresh.

## Install

```bash
composer require pantry/sdk
# atau dari checkout: daftarkan PSR-4 Pantry\ -> packages/pantry-php/src/
```

## Quickstart

```php
<?php
use Pantry\PantryClient;

$client = PantryClient::create('https://pantry.example.com/v1/projects/prj_…', ANON_KEY);

$rows = $client->from('tasks')->eq('done', false)->order('title')->limit(10)->execute();
$client->from('tasks')->insert(['title' => 'Ship SDK', 'done' => false])->execute();
$client->from('tasks')->update(['done' => true])->eq('title', 'Ship SDK')->execute();

$payload = $client->auth->signIn('a@example.com', 'password-123');
$user = $client->auth->getUser();

$obj = $client->storage->from('assets')->upload('img/logo.png', $bytes, 'image/png');
$bytes = $client->storage->from('assets')->download('img/logo.png');
$signed = $client->storage->from('assets')->signedUrl('img/logo.png', 3600);

$admin = PantryClient::service(PROJECT_URL, SERVICE_KEY);
$admin->sql('SELECT _id, title FROM c_tasks LIMIT 10');
```

## Database

`$client->from('tasks')` membuat query builder untuk satu collection.

```php
// Baca
$client->from('tasks')->eq('status', 'active')->limit(25)->execute();
$client->from('tasks')->order('title', false)->execute();
$client->from('tasks')->byId('rec_…');            // langsung eksekusi

// Tulis
$client->from('tasks')->insert(['title' => 'Baru'])->execute();
$client->from('tasks')->update(['done' => true])->eq('title', 'Baru')->execute();
$client->from('tasks')->delete()->eq('done', true)->execute();
```

Filter: `eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `like`, `ilike`, `inList`,
`isVal`, `isNot`. Pengurutan: `order($field, $ascending = true)`.

Batasan:

- Nama collection/field harus ada di schema Pantry; field tak dikenal → 422.
- `_id`, `_created_at`, `_updated_at` read-only.
- `update()`/`delete()` ber-filter mengambil row yang cocok lalu PATCH/DELETE
  satu per satu — API tidak punya bulk mutation.
- Rows dan payload adalah array PHP biasa.
- `insert()` dengan list membuat satu row per POST, berurutan; kegagalan di
  tengah melempar error dan row sebelumnya tetap tersimpan.
- `executeCount()` mengembalikan total server (`total` envelope) untuk filter
  saat ini; `executeList()` mengembalikan envelope penuh.
- Tidak ada `upsert()`: API tidak menyediakan endpoint upsert.

Policy server tetap berlaku: tanpa grant tetap 401/403, row filter di server.

## Schema & permissions (service client)

Method bertipe untuk schema dan grant collection (server menolak anon key):

```php
$service->createCollection('notes', [['name' => 'body', 'type' => 'string', 'required' => true]]);
$service->addField('notes', ['name' => 'pinned', 'type' => 'boolean']);
$collections = $service->listCollections();
$service->setPermissions('notes', ['subject_type' => 'anon', 'actions' => ['read']]); // using/check opsional
$service->deletePermissions('notes', 'anon'); // subject_id tersimpan "*"
$service->deleteCollection('notes');
```

Filter builder menggabungkan semua kondisi dengan AND, atau OR setelah
`->or()`. API hanya punya satu grup datar (tanpa AND/OR campuran).

## SQL read-only untuk service client

```php
$admin = PantryClient::service(PROJECT_URL, SERVICE_KEY);
$res = $admin->sql('SELECT _id, title FROM c_tasks LIMIT 10');
// $res['columns'], $res['rows']
```

- Hanya satu `SELECT` / `WITH ... SELECT`, read-only.
- Client anon menolak `sql()` secara lokal (tanpa request).

## Auth

```php
$client->auth->signUp(['email' => $email, 'password' => $pass, 'name' => 'A', 'metadata' => ['plan' => 'free']]);
$payload = $client->auth->signIn($email, $pass);
$user = $client->auth->getUser();
$client->auth->signOut();
$payload = $client->auth->refresh($refreshToken);
$client->auth->requestPasswordReset($email);
$client->auth->resetPassword($token, $newPassword);
$client->auth->changePassword($currentPassword, $newPassword);
$user = $client->auth->verifyEmail($token);
$client->auth->resendVerification($email);
$client->auth->requestMagicLink($email);
$payload = $client->auth->magicLink($token);
$providers = $client->auth->providers();
$startUrl = $client->auth->oauthStartURL('github'); // redirect browser ke sini
```

## Storage

```php
$bucket = $client->storage->from('assets');
$view = $bucket->list('images/', ['limit' => 50, 'offset' => 0]);
$obj = $bucket->upload('images/2026/logo.png', $bytes, 'image/png');
$bytes = $bucket->download('images/2026/logo.png');
$bucket->remove('images/2026/logo.png');
$obj = $bucket->move('images/a.png', 'images/b.png'); // rename, tidak menimpa target
$signed = $bucket->signedUrl('images/2026/logo.png', 3600);

$buckets = $client->storage->listBuckets();
$created = $client->storage->createBucket('assets', ['maxFileMB' => 10, 'public' => false]);
$client->storage->updateBucket('assets', ['public' => true]);
```

- Upload adalah file mentah ke path object, bukan JSON.
- Bucket `public` mengizinkan read publik; write/delete tetap butuh grant.
- `signedUrl` mengembalikan array dengan `signedUrl`, `signed_url`, `path`,
  `expiresAt`, `expires_at`.

## Realtime

```php
$channel = $client->channel('tasks-live');
$channel->on('INSERT', 'tasks', function (array $payload) {
    // $payload['record']
});
$channel->subscribe(); // blocking; atau iterate $channel->stream()

$channel->send('ping', ['ok' => true]);
$presence = $channel->presence();
```

Realtime berbasis SSE, process-local, tanpa replay setelah reconnect. Ambil
ulang data via query bila koneksi putus.

## Errors

Semua kegagalan melempar `PantryError` dengan `$e->status`, `$e->code()`,
`$e->requestId`, dan `$e->getMessage()`. Tangani berdasarkan status:

- `401` credential kurang; `403` policy/IP/scope menolak;
- `404` tidak ditemukan/sengaja disembunyikan; `409` konflik unik/nama;
- `422` body/query tidak valid; `429` rate limit.

## API notes

- Transport stream PHP bisa diinjeksi lewat opsi `transport` (callable) untuk test.
- `in`/`is` kata kunci PHP, jadi builder memakai `inList()` / `isVal()` / `isNot()`.
- Jangan pakai service client di kode yang dikirim ke pengguna.

## Troubleshooting singkat

- **`sql() requires a service (server) key`** — Anda memakai anon client;
  gunakan `PantryClient::service` di server.
- **401 setelah login di tempat lain** — token tidak diteruskan/kedaluwarsa;
  kirim `accessToken` atau `refreshToken` yang masih valid.
- **403 pada collection yang terlihat di dashboard** — dashboard memakai sesi
  owner via console bridge; aplikasi memakai anon/user credential dan policy.
  Atur grant untuk subjek yang benar.
- **Signed URL langsung 404/403** — buat URL baru, cek path dan expiry.

Kontrak perilaku lengkap ada di `packages/pantry-js/README.md`.
