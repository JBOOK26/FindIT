<?php

declare(strict_types=1);

// Loaded only by the temporary CI configuration for a discovery POST.
final class NotificationSqlTrace
{
    private const FILE = '/run/findit-php/notification-sql-trace.log';
    private const IO_FAILURE = 'CI_SQL_TRACE_IO_FAILURE';
    private const DENIAL_PREFIX = 'notification-sql operation=upsert-match-notification stage=prepare'
        . ' result=error sqlstate=42000 driver=1143';
    private const DENIAL_PRIVILEGES = 'SELECT|INSERT|UPDATE';
    private const NOTIFICATION_COLUMNS = 'id|recipient_id|type|claim_id|lost_item_id|found_item_id'
        . '|event_key|created_at|read_at|unavailable_at';
    private const DENIAL_MESSAGE = '/\A(?<privilege>' . self::DENIAL_PRIVILEGES . ')'
        . " command denied to user '[^'\\x00-\\x1f\\x7f]{1,192}'@'[^'\\x00-\\x1f\\x7f]{1,255}'"
        . " for column '(?<column>" . self::NOTIFICATION_COLUMNS . ")' in table 'notifications'\\z/";
    private const RECORD = '/\Anotification-sql operation=(?:'
        . '(?:open-lost-reports|rank-found-candidates|lock-report-pair|lock-active-student'
        . '|check-match-recipient|upsert-match-notification) stage=(?<discoveryStage>prepare|bind|execute|fetch)'
        . '|(?:session-account|count-unread-notifications|other-statement) stage=(?:prepare|bind|execute|fetch)'
        . '|connect stage=open|session-time-zone stage=execute|transaction stage=(?:begin|commit|rollback))'
        . ' result=(?<result>ok|error) sqlstate=(?:[0-9A-Z]{5}|-) driver=(?:[0-9]{1,6}|-)'
        . '(?<denial> (?:denial=unknown|denied_privilege=(?:' . self::DENIAL_PRIVILEGES . ')'
        . ' denied_column=(?:' . self::NOTIFICATION_COLUMNS . ')))?\z/';

    public static function statementLabel(string $sql): string
    {
        return match (true) {
            str_starts_with($sql, 'SELECT full_name, role FROM users') => 'session-account',
            str_contains($sql, 'FROM items FORCE INDEX (idx_items_reporter)') => 'open-lost-reports',
            str_contains($sql, 'INNER JOIN items found ON found.category_id') => 'rank-found-candidates',
            str_ends_with($sql, 'ORDER BY id LOCK IN SHARE MODE') => 'lock-report-pair',
            str_starts_with($sql, 'SELECT id FROM users WHERE id = :id')
                && str_ends_with($sql, 'FOR UPDATE') => 'lock-active-student',
            str_starts_with($sql, 'SELECT lost.reporter_id FROM items lost') => 'check-match-recipient',
            str_starts_with($sql, 'INSERT INTO notifications (') => 'upsert-match-notification',
            str_starts_with($sql, 'SELECT COUNT(*) FROM notifications n') => 'count-unread-notifications',
            default => 'other-statement',
        };
    }

    public static function observe(string $label, string $stage, Closure $call, bool $recordSuccess = true): mixed
    {
        try {
            $result = $call();
        } catch (PDOException $exception) {
            self::record($label, $stage, 'error', $exception);
            throw $exception;
        }

        if ($recordSuccess) {
            self::record($label, $stage, $result === false ? 'error' : 'ok');
        }

        return $result;
    }

    private static function record(string $label, string $stage, string $result, ?PDOException $exception = null): void
    {
        try {
            $info = $exception->errorInfo ?? [];
            $state = $info[0] ?? $exception?->getCode();
            $code = $info[1] ?? null;
            $state = is_string($state) && preg_match('/\A[0-9A-Z]{5}\z/', $state) === 1 ? $state : '-';
            $code = is_int($code) || is_string($code) ? (string) $code : '';
            $code = preg_match('/\A[0-9]{1,6}\z/', $code) === 1 ? $code : '-';
            $record = "notification-sql operation={$label} stage={$stage} result={$result} sqlstate={$state} driver={$code}";
            if ($record === self::DENIAL_PREFIX) {
                $record .= self::denialDetails($info[2] ?? null);
            }
            if (preg_match(self::RECORD, $record) === 1
                && file_put_contents(self::FILE, $record . "\n", FILE_APPEND | LOCK_EX) === strlen($record) + 1
            ) {
                return;
            }
        } catch (Throwable) {
            // A trace write must never replace a database result or exception.
        }

        try {
            error_log(self::IO_FAILURE);
        } catch (Throwable) {
            // Even the fallback logger can fail. Keep the database outcome intact.
        }
    }

    private static function denialDetails(mixed $message): string
    {
        if (!is_string($message) || preg_match(self::DENIAL_MESSAGE, $message, $fields) !== 1) {
            return ' denial=unknown';
        }

        return ' denied_privilege=' . $fields['privilege'] . ' denied_column=' . $fields['column'];
    }

    public static function printRecords(bool $httpSucceeded): bool
    {
        $records = is_readable(self::FILE) ? file(self::FILE, FILE_IGNORE_NEW_LINES) : [];
        $allValid = $records !== false;
        $reachedDiscovery = false;
        $executedDiscovery = false;
        foreach ($records ?: [] as $record) {
            $validRecord = preg_match(self::RECORD, $record, $fields) === 1;
            $needsDenialDetail = $record === self::DENIAL_PREFIX
                || str_starts_with($record, self::DENIAL_PREFIX . ' ');
            if (!$validRecord || $needsDenialDetail !== isset($fields['denial'])) {
                $allValid = false;
                continue;
            }
            echo $record, "\n";
            if (($fields['discoveryStage'] ?? '') !== '') {
                $reachedDiscovery = true;
                if ($fields['discoveryStage'] === 'execute' && $fields['result'] === 'ok') {
                    $executedDiscovery = true;
                }
            }
        }

        if (!$allValid) {
            fwrite(STDERR, "The notification SQL trace contained an unreadable or invalid record.\n");
        }
        if (!$reachedDiscovery) {
            fwrite(STDERR, "No notification discovery operation was recorded.\n");
        } elseif ($httpSucceeded && !$executedDiscovery) {
            fwrite(STDERR, "No notification discovery SQL execution succeeded in the trace.\n");
        }

        return $allValid && ($httpSucceeded ? $executedDiscovery : $reachedDiscovery);
    }
}

final class NotificationSqlTracePdo extends PDO
{
    public function __construct(string $dsn, string $username, string $password, array $options)
    {
        $options[PDO::ATTR_STATEMENT_CLASS] = [NotificationSqlTraceStatement::class];
        NotificationSqlTrace::observe('connect', 'open', fn () => parent::__construct($dsn, $username, $password, $options));
    }

    public function exec(string $statement): int|false
    {
        $label = str_starts_with($statement, 'SET SESSION time_zone') ? 'session-time-zone' : 'other-statement';
        return NotificationSqlTrace::observe($label, 'execute', fn () => parent::exec($statement));
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $label = NotificationSqlTrace::statementLabel($query);
        $statement = NotificationSqlTrace::observe($label, 'prepare', fn () => parent::prepare($query, $options));
        if ($statement instanceof NotificationSqlTraceStatement) {
            $statement->traceLabel = $label;
        }
        return $statement;
    }

    public function beginTransaction(): bool
    {
        return NotificationSqlTrace::observe('transaction', 'begin', fn () => parent::beginTransaction());
    }

    public function commit(): bool
    {
        return NotificationSqlTrace::observe('transaction', 'commit', fn () => parent::commit());
    }

    public function rollBack(): bool
    {
        return NotificationSqlTrace::observe('transaction', 'rollback', fn () => parent::rollBack());
    }
}

final class NotificationSqlTraceStatement extends PDOStatement
{
    public string $traceLabel = 'other-statement';

    public function execute(?array $params = null): bool
    {
        return NotificationSqlTrace::observe($this->traceLabel, 'execute', fn () => parent::execute($params));
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        return NotificationSqlTrace::observe($this->traceLabel, 'bind', fn () => parent::bindValue($param, $value, $type), false);
    }

    // A false result from a fetch can be a normal end of results. Trace exceptions only.
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return NotificationSqlTrace::observe($this->traceLabel, 'fetch', fn () => parent::fetch($mode, $cursorOrientation, $cursorOffset), false);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return NotificationSqlTrace::observe($this->traceLabel, 'fetch', fn () => parent::fetchAll($mode, ...$args), false);
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return NotificationSqlTrace::observe($this->traceLabel, 'fetch', fn () => parent::fetchColumn($column), false);
    }
}
