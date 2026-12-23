<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use App\Models\Employee;

class RestBreak extends Model
{
    protected $fillable = ['pet_id', 'dog_name', 'dog_lastname', 'wiw_user_id', 'break_type_id', 'rest_minutes', 'started_at', 'ended_at'];
    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];
    protected $appends = ['lunch_end_at'];

    public function getLunchEndAtAttribute(): ?string
    {
        if ($this->breakType?->behavior !== 'lunch' || !$this->started_at) return null;
        return $this->started_at
            ->copy()
            ->setTimezone(config('app.timezone'))
            ->startOfDay()
            ->setHour(13)
            ->utc()
            ->toIso8601String();
    }

    public function breakType(): BelongsTo
    {
        return $this->belongsTo(BreakType::class);
    }

    public function reasons(): BelongsToMany
    {
        return $this->belongsToMany(BreakReason::class, 'rest_break_reasons');
    }

    public function dog(): BelongsTo
    {
        return $this->belongsTo(Dog::class, 'pet_id', 'pet_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'wiw_user_id', 'wiw_user_id');
    }
}
