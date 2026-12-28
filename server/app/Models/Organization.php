<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Organization extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = ['owner_id','name','slug','description'];

    public function owner() { return $this->belongsTo(User::class, 'owner_id'); }
    public function members() { return $this->belongsToMany(User::class, 'organization_members')->withPivot('role')->withTimestamps(); }
    public function spaces() { return $this->hasMany(Space::class)->orderBy('position'); }
    public function collections() { return $this->hasMany(Collection::class)->orderBy('position'); }
    public function items() { return $this->hasMany(Item::class)->orderBy('position'); }
}
