<?php
declare(strict_types=1);

namespace Pantry;

/**
 * Supabase-style query builder for one collection (table).
 *
 *   $rows = $client->from('tasks')->eq('done', false)->order('title')->limit(10)->execute();
 */
class QueryBuilder
{
    private HttpClient $http;
    private string $table;
    private array $conditions = [];
    private string $groupOp = 'and';
    private array $sorts = [];
    private ?int $rangeFrom = null;
    private ?int $rangeCount = null;
    private ?string $singleId = null;
    private string $mode = 'select';
    /** @var mixed */
    private $payload;

    private const OP_MAP = [
        'eq' => 'eq', 'neq' => 'ne', 'ne' => 'ne', 'gt' => 'gt', 'gte' => 'gte',
        'lt' => 'lt', 'lte' => 'lte', 'like' => 'like', 'ilike' => 'like',
        'in' => 'in', 'nin' => 'nin', 'is' => 'eq', 'isnot' => 'ne',
    ];

    public function __construct(HttpClient $http, string $table)
    {
        $this->http = $http;
        $this->table = $table;
    }

    private function add(string $field, string $op, $value = null, ?array $values = null): self
    {
        $mapped = self::OP_MAP[$op] ?? $op;
        if ($mapped === 'in' || $mapped === 'nin') {
            $vals = $values ?? (is_array($value) ? $value : [$value]);
            $this->conditions[] = ['field' => $field, 'op' => $mapped, 'values' => array_values($vals)];
        } elseif ($op === 'is' || $op === 'isnot') {
            $this->conditions[] = ['field' => $field, 'op' => $mapped, 'value' => $value];
        } else {
            $this->conditions[] = ['field' => $field, 'op' => $mapped, 'value' => $value];
        }
        return $this;
    }

    public function eq(string $field, $value): self { return $this->add($field, 'eq', $value); }
    public function neq(string $field, $value): self { return $this->add($field, 'neq', $value); }
    public function gt(string $field, $value): self { return $this->add($field, 'gt', $value); }
    public function gte(string $field, $value): self { return $this->add($field, 'gte', $value); }
    public function lt(string $field, $value): self { return $this->add($field, 'lt', $value); }
    public function lte(string $field, $value): self { return $this->add($field, 'lte', $value); }
    public function like(string $field, string $pattern): self { return $this->add($field, 'like', $pattern); }
    public function ilike(string $field, string $pattern): self { return $this->add($field, 'like', $pattern); }
    public function inList(string $field, array $values): self { return $this->add($field, 'in', null, $values); }
    public function isVal(string $field, $value): self { return $this->add($field, 'is', $value); }
    public function isNot(string $field, $value): self { return $this->add($field, 'isnot', $value); }

    /** Combine every condition with OR instead of AND (one flat filter group;
     *  the API has no mixed AND/OR nesting). */
    public function or(): self { $this->groupOp = 'or'; return $this; }

    public function order(string $field, bool $ascending = true): self
    {
        $this->sorts[] = ['field' => $field, 'desc' => !$ascending];
        return $this;
    }

    public function limit(int $count): self
    {
        $this->rangeCount = $count;
        return $this;
    }

    public function range(int $from, ?int $to = null): self
    {
        $this->rangeFrom = $from;
        if ($to !== null) {
            $this->rangeCount = $to - $from + 1;
        }
        return $this;
    }

    public function byId(string $id): ?array
    {
        $this->singleId = $id;
        $this->mode = 'select';
        $data = $this->http->request('GET', $this->rowsPath('/' . rawurlencode($id)));
        return is_array($data) ? $data : null;
    }

    public function insert($values): self
    {
        $this->mode = 'insert';
        $this->payload = $values;
        return $this;
    }

    public function update(array $values): self
    {
        $this->mode = 'update';
        $this->payload = $values;
        return $this;
    }

    public function delete(): self
    {
        $this->mode = 'delete';
        return $this;
    }

    /** Supabase compatibility no-op (Pantry returns rows directly). */
    public function select(?string $columns = null): self { return $this; }

    private function rowsPath(string $suffix = ''): string
    {
        return $this->http->projectURL('database', '/collections/' . rawurlencode($this->table) . '/rows' . $suffix);
    }

    private function queryString(): string
    {
        $params = [];
        if ($this->conditions !== []) {
            $params['filter'] = json_encode(['op' => $this->groupOp, 'conditions' => $this->conditions]);
        }
        if ($this->sorts !== []) {
            $parts = [];
            foreach ($this->sorts as $s) {
                $parts[] = ($s['desc'] ? '-' : '') . $s['field'];
            }
            $params['sort'] = implode(',', $parts);
        }
        if ($this->rangeCount !== null) {
            $params['limit'] = $this->rangeCount;
        }
        if ($this->rangeFrom !== null) {
            $params['offset'] = $this->rangeFrom;
        }
        return HttpClient::encodeQuery($params);
    }

    /** @return array<int,array<string,mixed>> */
    public function execute(): array
    {
        if ($this->mode === 'insert') {
            // The API creates one row per POST; a list payload is inserted row
            // by row in order. A failure midway throws and leaves earlier rows
            // in place (no transaction to roll back).
            $values = is_array($this->payload) && array_is_list($this->payload)
                ? $this->payload
                : [$this->payload];
            $created = [];
            foreach ($values as $value) {
                $created[] = $this->http->request('POST', $this->rowsPath(), $value);
            }
            return $created;
        }
        if ($this->mode === 'update') {
            if ($this->singleId !== null && $this->singleId !== '') {
                $data = $this->http->request('PATCH', $this->rowsPath('/' . rawurlencode($this->singleId)), $this->payload);
                return [$data];
            }
            $updated = [];
            foreach ($this->listForUpdate() as $row) {
                $id = (string)($row['_id'] ?? '');
                $updated[] = $this->http->request('PATCH', $this->rowsPath('/' . rawurlencode($id)), $this->payload);
            }
            return $updated;
        }
        if ($this->mode === 'delete') {
            if ($this->singleId !== null && $this->singleId !== '') {
                $this->http->request('DELETE', $this->rowsPath('/' . rawurlencode($this->singleId)));
                return [];
            }
            foreach ($this->listForUpdate() as $row) {
                $id = (string)($row['_id'] ?? '');
                $this->http->request('DELETE', $this->rowsPath('/' . rawurlencode($id)));
            }
            return [];
        }
        $data = $this->http->request('GET', $this->rowsPath() . $this->queryString());
        return HttpClient::asList($data)['items'];
    }

    /** Run a select and return the full list envelope (items/total/limit/offset). */
    public function executeList(): array
    {
        $data = $this->http->request('GET', $this->rowsPath() . $this->queryString());
        return HttpClient::asList($data);
    }

    /** Server-side total of rows matching the current filters (envelope `total`). */
    public function executeCount(): int
    {
        return (int)($this->executeList()['total'] ?? 0);
    }

    /** PHP alias for execute(). */
    public function fetch(): array { return $this->execute(); }

    private function listForUpdate(): array
    {
        $data = $this->http->request('GET', $this->rowsPath() . $this->queryString());
        return HttpClient::asList($data)['items'];
    }
}
