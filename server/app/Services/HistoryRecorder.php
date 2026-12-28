<?php
namespace App\Services;

use App\Models\Collection;
use App\Models\Group;
use App\Models\HistoryEvent;
use App\Models\Item;
use App\Models\Space;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class HistoryRecorder
{
    public static bool $suppressed = false;

    public static function register(): void
    {
        $map = [Item::class => 'item', Collection::class => 'collection', Group::class => 'group', Space::class => 'space'];
        foreach ($map as $class => $type) {
            $class::created(fn (Model $m) => self::record($type, $m, 'created', null, $m->getAttributes()));
            $class::updated(function (Model $m) use ($type) {
                // Ignore pure touch / counter-only changes with no dirty business fields.
                self::record($type, $m, 'updated', $m->getOriginal(), $m->getAttributes());
            });
            $class::deleted(fn (Model $m) => self::record($type, $m, 'deleted', $m->getAttributes(), null));
            if (method_exists($class, 'restored')) {
                $class::restored(fn (Model $m) => self::record($type, $m, 'restored', null, $m->getAttributes()));
            }
        }
    }

    public static function record(string $type, Model $model, string $action, ?array $before, ?array $after): void
    {
        if (self::$suppressed || empty($model->organization_id)) {
            return;
        }
        try {
            HistoryEvent::create([
                'organization_id' => $model->organization_id,
                'user_id' => Auth::id(),
                'entity_type' => $type,
                'entity_id' => $model->id,
                'action' => $action,
                'before' => $before,
                'after' => $after,
            ]);
        } catch (\Throwable) {
            // History must never break the primary write (e.g. during migrations/seeding before table exists).
        }
    }

    public static function withoutRecording(callable $fn): mixed
    {
        self::$suppressed = true;
        try {
            return $fn();
        } finally {
            self::$suppressed = false;
        }
    }
}
