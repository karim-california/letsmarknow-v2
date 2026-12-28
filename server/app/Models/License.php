<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
class License extends Model {
    use HasUuids;
    protected $fillable = ['organization_id','code_hash','plan_key','seats','status','issued_by','redeemed_at','expires_at'];
    protected $hidden = ['code_hash'];
    protected function casts(): array { return ['seats'=>'integer','redeemed_at'=>'datetime','expires_at'=>'datetime']; }
    public function organization(){ return $this->belongsTo(Organization::class); }
}
