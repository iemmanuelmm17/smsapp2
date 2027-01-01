<?php
declare(strict_types=1);

/** Structured, redacted error logging. Users only ever see the ref id. */
final class Logger
{
    public function __construct(private PDO $pdo) {}

    public function log(string $level, ?int $userId, string $action, string $summary, mixed $detail = null, array $context = []): string
    {
        $ref = Util::uuid();
        $detailText = '';
        if ($detail instanceof Throwable) {
            $detailText = get_class($detail) . ': ' . $detail->getMessage();
            $context['trace_top'] = $detail->getTrace();
        } elseif (is_string($detail)) {
            $detailText = $detail;
        } elseif ($detail !== null) {
            $detailText = (string)json_encode(Util::redact($detail));
        }
        $context['ip'] = $_SERVER['REMOTE_ADDR'] ?? '';
        try {
            $this->pdo->prepare(
                "INSERT INTO error_logs(ref_id, level, app_user_id, action, summary, detail, context, ip)
                 VALUES(?,?,?,?,?,?,?,?)"
            )->execute([
                $ref, $level, $userId, $action, $summary,
                Util::redactText($detailText),
                (string)json_encode(Util::redact($context)),
                $_SERVER['REMOTE_ADDR'] ?? '',
            ]);
        } catch (Throwable) {
            // Logging must never break the request path.
        }
        return $ref;
    }

    public function info(?int $userId, string $action, string $summary, mixed $detail = null): string
    {
        return $this->log('info', $userId, $action, $summary, $detail);
    }
}
