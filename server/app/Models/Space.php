<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Space extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['organization_id','name','slug','description','icon','color','position','is_starred','visibility'];

    protected function casts(): array { return ['is_starred'=>'boolean','position'=>'integer']; }
    public function organization() { return $this->belongsTo(Organization::class); }
    public function collections() { return $this->hasMany(Collection::class)->orderBy('position'); }
}
