<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CleaningStatus extends Model
{
    use HasFactory;

    protected $table = 'cleaning_status';
    protected $fillable = ['cabin_id', 'cleaning_type', 'wiw_user_id', 'completed_at', 'created_by', 'created_at', 'updated_by', 'updated_at'];
    protected $primaryKey = 'cabin_id';
    public $incrementing = false;
    public $timestamps = false;

    const string STATUS_DAILY = 'daily';
    const string STATUS_DEEP = 'deep';
    const string STATUS_DEPARTED = 'departed';

    public static function getStatusOptions(): array
    {
        return [
            self::STATUS_DAILY,
            self::STATUS_DEEP,
            self::STATUS_DEPARTED,
        ];
    }

    public function cabin(): HasOne
    {
        return $this->hasOne(Cabin::class, 'id', 'cabin_id');
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class, 'wiw_user_id', 'wiw_user_id');
    }

}
