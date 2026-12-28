<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
class BugReport extends Model {
    use HasUuids;
    protected $fillable = ['user_id','organization_id','session_id','title','description','payload','screenshots','status'];
    protected function casts(): array { return ['payload'=>'array','screenshots'=>'array']; }
    public function user(){ return $this->belongsTo(User::class); }
    public function organization(){ return $this->belongsTo(Organization::class); }
}
