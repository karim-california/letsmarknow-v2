<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ScopesToOrganization;
use App\Http\Controllers\Controller;
use App\Models\Collection;
use App\Models\Group;
use App\Models\Item;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class SearchController extends Controller
{
    use ScopesToOrganization;

    /**
     * GET v1/search?q=free text tag:name space:name is:starred domain:example.com
     * Filter values may be quoted: tag:"reading list" space:"My Space".
     */
    public function index(Request $request): JsonResponse
    {
        $org = $this->activeOrganization($request);
        $q = trim((string) $request->query('q', ''));

        [$filters, $freeText] = $this->parse($q);
        $words = $freeText === '' ? [] : preg_split('/\s+/', $freeText);

        $items = Item::where('organization_id', $org->id)->with('tags');
        foreach ($words as $word) {
            $like = '%'.$this->escapeLike($word).'%';
            $items->where(fn ($w) => $w
                ->where('title', 'like', $like)
                ->orWhere('url', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('domain', 'like', $like));
        }
        foreach ($filters['tag'] as $tag) {
            $items->whereHas('tags', fn ($w) => $w
                ->where('tags.organization_id', $org->id)
                ->where(fn ($t) => $t->where('tags.name', 'like', $this->escapeLike($tag))
                    ->orWhere('tags.slug', Str::slug($tag))));
        }
        foreach ($filters['space'] as $space) {
            $items->whereHas('space', fn ($w) => $w
                ->where(fn ($s) => $s->where('name', 'like', $this->escapeLike($space))
                    ->orWhere('slug', Str::slug($space))));
        }
        foreach ($filters['domain'] as $domain) {
            $items->where(fn ($w) => $w
                ->where('domain', 'like', $this->escapeLike($domain))
                ->orWhere('domain', 'like', '%.'.$this->escapeLike($domain)));
        }
        if ($filters['starred'] !== null) {
            $items->where('is_starred', $filters['starred']);
        }

        // tag:/domain: only describe items, so collections/groups cannot match them.
        $itemOnlyFilters = $filters['tag'] || $filters['domain'];

        $collections = Collection::where('organization_id', $org->id);
        $groups = Group::where('organization_id', $org->id);
        foreach ($words as $word) {
            $like = '%'.$this->escapeLike($word).'%';
            $collections->where('name', 'like', $like);
            $groups->where('name', 'like', $like);
        }
        foreach ($filters['space'] as $space) {
            $collections->whereHas('space', fn ($w) => $w
                ->where(fn ($s) => $s->where('name', 'like', $this->escapeLike($space))
                    ->orWhere('slug', Str::slug($space))));
            $groups->whereHas('space', fn ($w) => $w
                ->where(fn ($s) => $s->where('name', 'like', $this->escapeLike($space))
                    ->orWhere('slug', Str::slug($space))));
        }
        if ($filters['starred'] !== null) {
            $collections->where('is_starred', $filters['starred']);
            $groups->where('is_starred', $filters['starred']);
        }

        return response()->json(['data' => [
            'items' => $items->orderBy('position')->get(),
            'collections' => $itemOnlyFilters ? [] : $collections->orderBy('position')->get(),
            'groups' => $itemOnlyFilters ? [] : $groups->orderBy('position')->get(),
        ]]);
    }

    /** @return array{0: array{tag: string[], space: string[], domain: string[], starred: ?bool}, 1: string} */
    private function parse(string $q): array
    {
        $filters = ['tag' => [], 'space' => [], 'domain' => [], 'starred' => null];
        $free = [];

        preg_match_all('/(\w+):(?:"([^"]+)"|(\S+))|"([^"]+)"|(\S+)/', $q, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $key = strtolower($match[1] ?? '');
            $value = ($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? '');
            if ($key !== '' && $value !== '') {
                if (in_array($key, ['tag', 'space', 'domain'], true)) {
                    $filters[$key][] = $value;
                    continue;
                }
                if ($key === 'is' && in_array(strtolower($value), ['starred', 'unstarred'], true)) {
                    $filters['starred'] = strtolower($value) === 'starred';
                    continue;
                }
            }
            $token = ($match[4] ?? '') !== '' ? $match[4] : ($match[5] ?? $match[0]);
            if ($token !== '') {
                $free[] = $token;
            }
        }

        return [$filters, trim(implode(' ', $free))];
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
