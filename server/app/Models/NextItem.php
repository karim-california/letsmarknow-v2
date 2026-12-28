<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
class NextItem extends Model {
    use HasUuids, SoftDeletes;
    protected $fillable = ['organization_id','user_id','item_id','title','url','note','position','completed_at'];
    protected function casts(): array { return ['position'=>'integer','completed_at'=>'datetime']; }
    public function organization(){ return $this->belongsTo(Organization::class); }
    public function item(){ return $this->belongsTo(Item::class); }
}
