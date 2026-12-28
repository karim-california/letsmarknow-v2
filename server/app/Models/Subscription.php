<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
class Subscription extends Model {
    use HasUuids;
    protected $fillable = ['organization_id','plan_id','plan_key','status','provider','provider_subscription_id','current_period_ends_at','cancelled_at'];
    protected function casts(): array { return ['current_period_ends_at'=>'datetime','cancelled_at'=>'datetime']; }
    public function organization(){ return $this->belongsTo(Organization::class); }
    public function plan(){ return $this->belongsTo(Plan::class); }
}
