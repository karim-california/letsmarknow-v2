<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
class FeatureFlag extends Model {
    use HasUuids;
    protected $fillable = ['key','name','description','enabled','rollout_percentage','rules'];
    protected function casts(): array { return ['enabled'=>'boolean','rollout_percentage'=>'integer','rules'=>'array']; }
}
