<?php

namespace App\Services;

use App\Mail\AdminErrorNotificationMail;
use App\Models\SystemSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Emails the admin when an unhandled server error reaches a
 * customer, so "the admin has been notified" is a fact, not a
 * comforting line. Queued on the emails queue, deduplicated for
 * 15 minutes per identical error, and carries no request payload,
 * credentials or customer PII.
 *
 * Recipients: the admin_error_notification_email setting when set,
 * every super-admin email, and the agent_support_email setting
 * (support@fuwa.ng by default, same as the queue-age alert).
 */
class AdminErrorNotifier
{
    public const QUEUED = 'queued';
    public const DEDUPED = 'deduped';
    public const UNAVAILABLE = 'unavailable';

    private const DEDUPE_SECONDS = 900;

    /**
     * @return string one of QUEUED, DEDUPED (admin already emailed
     *                for this identical error inside the window),
     *                or UNAVAILABLE (no recipient or queueing
     *                failed; copy must not claim notification)
     */
    public function notify(Throwable $e, ?Request $request = null, ?string $context = null): string
    {
        try {
            $context ??= $request
                ? strtoupper($request->method()) . ' /' . ltrim($request->path(), '/')
                : 'Background process';

            $fingerprint = sha1(implode('|', [
                get_class($e),
                $e->getFile(),
                (string) $e->getLine(),
                $context,
            ]));

            try {
                if (! Cache::add('admin-error-notify:' . $fingerprint, true, self::DEDUPE_SECONDS)) {
                    return self::DEDUPED;
                }
            } catch (Throwable) {
                // Cache trouble must not silence the alert.
            }

            $recipients = $this->recipients();
            if ($recipients === []) {
                $this->forgetDedupe($fingerprint);

                return self::UNAVAILABLE;
            }

            $referenceId = (string) ($request?->attributes->get('correlation_id') ?: substr($fingerprint, 0, 12));

            Mail::to($recipients)->queue(new AdminErrorNotificationMail(
                context: $context,
                exceptionClass: get_class($e),
                sanitisedMessage: self::sanitise($e->getMessage()),
                location: basename($e->getFile()) . ':' . $e->getLine(),
                referenceId: $referenceId,
                occurredAt: now()->timezone('Africa/Lagos')->format('d M Y, g:i a') . ' WAT',
            ));

            return self::QUEUED;
        } catch (Throwable $notifyFailure) {
            try {
                Log::warning('Admin error notification could not be queued: ' . $notifyFailure->getMessage());
            } catch (Throwable) {
            }

            return self::UNAVAILABLE;
        }
    }

    /** @return list<string> */
    private function recipients(): array
    {
        $recipients = collect();

        try {
            $configured = SystemSetting::get('admin_error_notification_email');
            if (is_string($configured) && trim($configured) !== '') {
                $recipients->push(trim($configured));
            }

            if (Schema::hasTable('admins')) {
                $recipients = $recipients->merge(
                    DB::table('admins')->where('is_super_admin', 1)->pluck('email')
                );
            }

            $support = SystemSetting::get('agent_support_email', 'support@fuwa.ng');
            if (is_string($support) && trim($support) !== '') {
                $recipients->push(trim($support));
            }
        } catch (Throwable) {
            // Settings/admin lookup failure: fall through with
            // whatever was collected; empty means UNAVAILABLE.
        }

        return $recipients
            ->filter(fn ($email) => is_string($email) && filter_var(trim($email), FILTER_VALIDATE_EMAIL))
            ->map(fn ($email) => strtolower(trim($email)))
            ->unique()
            ->values()
            ->all();
    }

    private function forgetDedupe(string $fingerprint): void
    {
        try {
            Cache::forget('admin-error-notify:' . $fingerprint);
        } catch (Throwable) {
        }
    }

    /**
     * Strip anything that could be customer data or a secret from
     * the exception message before it leaves in an email: email
     * addresses, long digit runs (phone/NIN/account), and long
     * token-like strings.
     */
    public static function sanitise(string $message): string
    {
        $clean = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $message) ?? $message;
        $clean = preg_replace('/\d[\d\s\-]{6,}\d/', '[number]', $clean) ?? $clean;
        $clean = preg_replace('/[A-Za-z0-9_\-]{32,}/', '[token]', $clean) ?? $clean;
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);

        return $clean === '' ? '(no message)' : mb_substr($clean, 0, 300);
    }
}
