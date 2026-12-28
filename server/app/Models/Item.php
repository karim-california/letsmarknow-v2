<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Item extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['organization_id','space_id','collection_id','group_id','title','url','domain','description','favicon_url','color','position','is_starred','source'];

    protected function casts(): array { return ['is_starred'=>'boolean','position'=>'integer']; }
    public function organization() { return $this->belongsTo(Organization::class); }
    public function space() { return $this->belongsTo(Space::class); }
    public function collection() { return $this->belongsTo(Collection::class); }
    public function group() { return $this->belongsTo(Group::class); }
    public function tags() { return $this->belongsToMany(Tag::class, 'item_tags')->withTimestamps(); }
}
