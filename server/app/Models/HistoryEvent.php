<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
class HistoryEvent extends Model {
    use HasUuids;
    protected $fillable = ['organization_id','user_id','entity_type','entity_id','action','before','after','undone_at'];
    protected function casts(): array { return ['before'=>'array','after'=>'array','undone_at'=>'datetime']; }
    public function organization(){ return $this->belongsTo(Organization::class); }
    public function user(){ return $this->belongsTo(User::class); }
}
