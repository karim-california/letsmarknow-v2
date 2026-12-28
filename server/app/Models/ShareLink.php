<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
class ShareLink extends Model {
    use HasUuids;
    protected $fillable = ['organization_id','created_by','target_type','target_id','slug','title','password_hash','expires_at','visibility','allow_copy','view_count','click_count','revoked_at'];
    protected $hidden = ['password_hash'];
    protected function casts(): array { return ['expires_at'=>'datetime','revoked_at'=>'datetime','allow_copy'=>'boolean','view_count'=>'integer','click_count'=>'integer']; }
    public function organization(){ return $this->belongsTo(Organization::class); }
    public function creator(){ return $this->belongsTo(User::class,'created_by'); }
    public function isActive(): bool { return !$this->revoked_at && $this->visibility==='public' && (!$this->expires_at || $this->expires_at->isFuture()); }
}
