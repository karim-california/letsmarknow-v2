<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Tag extends Model
{
    use HasUuids;

    protected $fillable = ['organization_id','created_by','name','slug','color','usage_count'];

    protected function casts(): array { return ['usage_count'=>'integer']; }
    public function organization() { return $this->belongsTo(Organization::class); }
    public function items() { return $this->belongsToMany(Item::class, 'item_tags')->withTimestamps(); }
}
