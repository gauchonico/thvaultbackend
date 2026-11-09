<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Referral extends Model
{
    protected $fillable = [
        'referrer_id', 'referred_id', 'code', 'status', 'reject_reason', 'device_id', 'ip',
        'payment_id', 'converted_at', 'reward_days', 'reward_plan_id',
    ];

    protected $casts = ['converted_at' => 'datetime'];

    protected $hidden = ['device_id', 'ip'];

    public function referrer()
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function referred()
    {
        return $this->belongsTo(User::class, 'referred_id');
    }

    public function rewardPlan()
    {
        return $this->belongsTo(Plan::class, 'reward_plan_id');
    }
}
