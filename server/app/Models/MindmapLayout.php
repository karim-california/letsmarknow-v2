<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
class MindmapLayout extends Model {
    use HasUuids;
    protected $fillable = ['organization_id','scope_type','scope_id','layout'];
    protected function casts(): array { return ['layout'=>'array']; }
    public function organization(){ return $this->belongsTo(Organization::class); }
}
