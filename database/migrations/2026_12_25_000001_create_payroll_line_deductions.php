<?php

use App\Models\PayrollRun;
use App\Services\PayrollSettlement;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_line_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_record_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 16, 2);
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();
            $table->unique(['payroll_line_id', 'employee_record_id']);
        });

        $settlement = new PayrollSettlement;

        // Payrolls still in progress: reserve the advances and penalties they already deduct.
        PayrollRun::whereIn('status', ['draft', 'submitted', 'finance_reviewed', 'ceo_reviewed', 'approved', 'rejected'])
            ->orderBy('period_end')->get()
            ->each(fn (PayrollRun $run) => $run->lines()->get()->each(fn ($line) => $settlement->allocate($line)));

        // Payrolls held open only by employees with no net pay: everyone else is funded, so correct the status.
        PayrollRun::where('status', 'partly_funded')->get()->each(function (PayrollRun $run) {
            if ($run->lines()->waitingForFunding()->exists()) return;
            $withdrawn = round((float) $run->lines()->sum('wallet_withdrawn'), 2);
            $complete = $withdrawn >= round((float) $run->lines()->sum('wallet_credited'), 2);
            $run->update(['status' => $complete ? 'paid' : ($withdrawn > 0 ? 'partly_paid' : 'funded'),
                'paid_at' => $complete ? DB::table('staff_salary_wallet_transactions')->where('payroll_run_id', $run->id)->max('created_at') : null]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_line_deductions');
    }
};
