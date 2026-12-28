<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Collection extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['organization_id','space_id','name','slug','description','color','position','is_starred','default_view_mode'];

    protected function casts(): array { return ['is_starred'=>'boolean','position'=>'integer']; }
    public function organization() { return $this->belongsTo(Organization::class); }
    public function space() { return $this->belongsTo(Space::class); }
    public function groups() { return $this->hasMany(Group::class)->orderBy('position'); }
    public function items() { return $this->hasMany(Item::class)->orderBy('position'); }
}
