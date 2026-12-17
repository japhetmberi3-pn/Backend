<?php

namespace App\Console\Commands;

use App\Models\Backoffice\CrmFollowup;
use App\Services\Settings;
use App\Services\StaffNotifier;
use App\Support\AppContext;
use Illuminate\Console\Command;

/** Relances commerciales : rappel avant l'heure prévue, et bilan matinal des relances en retard. */
class RemindFollowups extends Command
{
    protected $signature = 'crm:remind {--overdue : Bilan des relances en retard}';

    protected $description = 'Rappelle leurs relances aux commerciaux';

    public function handle(): int
    {
        AppContext::use(AppContext::BACKOFFICE);

        if ($this->option('overdue')) {
            $late = CrmFollowup::where('status', 'pending')->whereNotNull('assigned_to')->where('due_at', '<', now())->selectRaw('assigned_to, COUNT(*) as n')->groupBy('assigned_to')->pluck('n', 'assigned_to');
            foreach ($late as $staffId => $n) {
                StaffNotifier::toStaff($staffId, 'crm', 'Relances en retard', $n > 1 ? "{$n} relances attendent une action." : 'Une relance attend une action.', '/admin/crm/relances?vue=overdue');
            }
            $this->info("{$late->count()} commercial(aux) prévenu(s).");

            return self::SUCCESS;
        }

        $sent = 0;
        CrmFollowup::with('account')->where('status', 'pending')->whereNull('reminded_at')->whereNotNull('assigned_to')
            ->where('due_at', '<=', now()->addMinutes((int) Settings::get('crm_reminder_minutes')))
            ->eachById(function (CrmFollowup $f) use (&$sent) {
                $f->update(['reminded_at' => now()]);
                StaffNotifier::toStaff($f->assigned_to, 'crm', CrmFollowup::TYPES[$f->type] . " · {$f->account->name}", $f->note ?: 'Relance prévue maintenant.', "/admin/crm/{$f->crm_account_id}");
                $sent++;
            });
        $this->info("{$sent} rappel(s) envoyé(s).");

        return self::SUCCESS;
    }
}
