<?php

namespace App\Support;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Writes the activity log. Never throws: an audit hiccup must not roll back
 * the change it is describing.
 */
final class Audit
{
    /** Fields never written to the log, whatever model they appear on. */
    private const REDACT = ['password', 'remember_token', 'code_hash', 'google_id', 'admin_hash', 'token'];

    public static function log(string $action, ?Model $subject = null, ?string $summary = null, ?array $changes = null): void
    {
        try {
            $request = request();
            $user = $request->user() ?? auth()->user();

            ActivityLog::create([
                'user_id'      => $user?->id,
                'action'       => $action,
                'subject_type' => $subject ? class_basename($subject) : null,
                'subject_id'   => $subject?->getKey(),
                'summary'      => $summary ? mb_substr($summary, 0, 255) : null,
                'changes'      => $changes ? self::redact($changes) : null,
                'channel'      => app()->runningInConsole() ? 'console' : ($request->is('api/*') ? 'app' : 'web'),
                'ip'           => app()->runningInConsole() ? null : $request->ip(),
                'device'       => app()->runningInConsole() ? null : mb_substr((string) ($request->header('X-Device') ?: $request->userAgent()), 0, 160),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function redact(array $changes): array
    {
        foreach ($changes as $key => $_) {
            if (is_string($key) && in_array($key, self::REDACT, true)) {
                $changes[$key] = '[redacted]';
            }
        }

        array_walk_recursive($changes, function (&$value, $key) {
            if (is_string($key) && in_array($key, self::REDACT, true)) {
                $value = '[redacted]';
            }
        });

        return $changes;
    }
}
