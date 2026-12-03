<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TemplePayrollExpense extends Model
{
    protected $table = 'temple_payroll_and_expenses';

    protected $fillable = [
        'destination_id', 'temple_employee_id', 'recorded_by_user_id', 'kind',
        'description', 'amount', 'recorded_on', 'reference',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'recorded_on' => 'date'];
    }

    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(TempleEmployee::class, 'temple_employee_id');
    }
}
