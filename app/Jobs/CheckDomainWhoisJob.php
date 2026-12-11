<?php

namespace App\Jobs;

use App\Models\Domain;
use App\Services\AlertNotifier;
use App\Services\WhoisService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Throwable;

class CheckDomainWhoisJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public int $domainId) {}

    public function handle(
        WhoisService $whoisService,
        AlertNotifier $notifier
    ): void {
        $domain = Domain::find($this->domainId);

        if (! $domain) {
            return;
        }

        try {
            $result = $whoisService->lookup($domain->domain);
        } catch (Throwable $exception) {
            $domain->last_checked_at = now();
            $domain->status = $domain->expires_at ? $domain->status : 'error';
            $domain->last_error = Str::limit($exception->getMessage(), 255, '');
            $domain->save();

            return;
        }

        $domain->last_checked_at = now();

        if (filled($result['raw_whois'] ?? null)) {
            $domain->raw_whois = $result['raw_whois'];
        }

        if (filled($result['registrar'] ?? null)) {
            $domain->registrar = $result['registrar'];
        }

        if (! ($result['success'] ?? false) || ! ($result['expires_at'] ?? null)) {
            $domain->last_error = Str::limit((string) ($result['error'] ?? 'Дата истечения не найдена'), 255, '');

            if (! $domain->expires_at) {
                $domain->status = 'error';
            }

            $domain->save();

            return;
        }

        $domain->expires_at = $result['expires_at'];
        $domain->last_error = null;

        $daysLeft = (int) round(now()->startOfDay()->diffInDays(
            $domain->expires_at->copy()->startOfDay(),
            false,
        ));

        if ($daysLeft < 0) {
            $domain->status = 'expired';
        } elseif ($daysLeft < 30) {
            $domain->status = 'expiring';
        } else {
            $domain->status = 'active';
        }

        $domain->save();

        $this->notifyIfNeeded($domain, $daysLeft, $notifier);
    }

    protected function notifyIfNeeded(
        Domain $domain,
        int $daysLeft,
        AlertNotifier $notifier
    ): void {
        if ($daysLeft >= 30) {
            return;
        }

        $marker = $daysLeft < 0 ? -1 : $daysLeft;

        $telegramDue = ! (
            $domain->last_expiry_notified_days === $marker
            && $domain->last_expiry_notified_at?->isToday()
        );

        $mailDue = ! (
            $domain->last_expiry_mailed_days === $marker
            && $domain->last_expiry_mailed_at?->isToday()
        );

        if (! $telegramDue && ! $mailDue) {
            return;
        }

        $message = $daysLeft < 0
            ? implode("\n", [
                '🚨 <b>Домен истёк</b>',
                '',
                'Домен: <b>'.e($domain->domain).'</b>',
                'Дата истечения: <b>'.optional($domain->expires_at)->format('Y-m-d H:i').'</b>',
                'Регистратор: <b>'.e($domain->registrar ?? '-').'</b>',
            ])
            : implode("\n", [
                '⚠️ <b>Срок действия домена скоро истекает</b>',
                '',
                'Домен: <b>'.e($domain->domain).'</b>',
                'Осталось дней: <b>'.$daysLeft.'</b>',
                'Истекает: <b>'.optional($domain->expires_at)->format('Y-m-d H:i').'</b>',
                'Регистратор: <b>'.e($domain->registrar ?? '-').'</b>',
            ]);

        $updates = [];

        if ($telegramDue && $notifier->sendTelegram($message)) {
            $updates['last_expiry_notified_at'] = now();
            $updates['last_expiry_notified_days'] = $marker;
        }

        if ($mailDue && $notifier->sendMail($message)) {
            $updates['last_expiry_mailed_at'] = now();
            $updates['last_expiry_mailed_days'] = $marker;
        }

        if ($updates !== []) {
            $domain->update($updates);
        }
    }
}
