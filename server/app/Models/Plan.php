<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
class Plan extends Model {
    use HasUuids;
    protected $fillable = ['key','name','price_cents','currency','interval','features','entitlements','active'];
    protected function casts(): array { return ['price_cents'=>'integer','features'=>'array','entitlements'=>'array','active'=>'boolean']; }
}
