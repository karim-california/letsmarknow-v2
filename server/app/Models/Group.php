<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Group extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['organization_id','space_id','collection_id','name','color','position','is_starred','is_hidden'];

    protected $table = 'groups';
    protected function casts(): array { return ['is_starred'=>'boolean','is_hidden'=>'boolean','position'=>'integer']; }
    public function organization() { return $this->belongsTo(Organization::class); }
    public function space() { return $this->belongsTo(Space::class); }
    public function collection() { return $this->belongsTo(Collection::class); }
    public function items() { return $this->hasMany(Item::class)->orderBy('position'); }
}
