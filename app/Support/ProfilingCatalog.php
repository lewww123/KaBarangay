<?php

namespace App\Support;

use App\Models\ProfilingCategory;
use App\Models\ProfilingFieldDefinition;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;

final class ProfilingCatalog
{
    public function __construct(
        private readonly ProfilingAccess $access,
        private readonly ProfilingInputConfiguration $inputs,
    ) {}

    /** @return Collection<int, ProfilingFieldDefinition> */
    public function definitions(): Collection
    {
        return ProfilingRequestCache::remember('catalog.definitions', fn (): Collection => ProfilingFieldDefinition::query()
            ->with('category')
            ->orderBy('category_id')
            ->orderBy('display_order')
            ->get());
    }

    /** @return Collection<int|string, ProfilingCategory> */
    public function activeCategories(): Collection
    {
        return ProfilingRequestCache::remember('catalog.categories.active', fn (): Collection => ProfilingCategory::query()
            ->where('is_active', true)
            ->orderBy('display_order')
            ->get()
            ->keyBy('category_key'));
    }

    /** @return Collection<int|string, ProfilingCategory> */
    public function allCategories(): Collection
    {
        return ProfilingRequestCache::remember('catalog.categories.all', fn (): Collection => ProfilingCategory::query()
            ->orderBy('display_order')
            ->get()
            ->keyBy('category_key'));
    }

    public function field(string $fieldKey): ?ProfilingFieldDefinition
    {
        return $this->definitions()
            ->first(fn (ProfilingFieldDefinition $definition): bool => $definition->field_key === $fieldKey);
    }

    /** @return array<string, mixed> */
    public function payload(?Authenticatable $user): array
    {
        $categories = $this->activeCategories()
            ->values()
            ->map(fn (ProfilingCategory $category): array => [
                'key' => $category->category_key,
                'label' => $category->label,
                'description' => $category->description,
                'display_order' => $category->display_order,
            ])
            ->all();

        return [
            'available' => true,
            'categories' => $categories,
            'fields' => $this->definitions()
                ->map(fn (ProfilingFieldDefinition $field): array => $this->publicField($field, $user))
                ->all(),
            'permissions' => $this->access->permissions($user),
        ];
    }

    /** @return array<string, mixed> */
    public function publicField(ProfilingFieldDefinition $field, ?Authenticatable $user): array
    {
        $sensitive = (bool) $field->is_sensitive;
        $canView = ! $sensitive || $this->access->canViewSensitive($user);
        $workingEnabled = (bool) config('profiling.field_inputs.'.$field->field_key.'.enabled', false);
        $configured = $field->is_active
            && ($field->availability_status === 'available' || $workingEnabled)
            && ((bool) $field->collection_enabled || $workingEnabled);
        $canEdit = $configured
            && $field->source_type === 'profiling'
            && (! $sensitive || ($this->access->canEditSensitive($user) && $this->access->healthCollectionEnabled()));
        $pendingMessage = $configured
            ? null
            : ($sensitive
                ? 'Health information collection is awaiting approval.'
                : 'This field is awaiting its official definition.');

        return [
            'field_key' => $field->field_key,
            'label' => $field->label,
            'description' => $field->description,
            'category_key' => $this->categoryKeyOf($field),
            'owner_type' => $field->owner_type,
            'data_type' => $this->inputs->effectiveDataType($field),
            'options' => array_values($this->inputs->optionLabels($field)),
            'input' => $this->inputs->publicInput($field),
            'display_order' => $field->display_order,
            'is_required' => (bool) $field->is_required,
            'is_active' => (bool) $field->is_active,
            'is_sensitive' => $sensitive,
            'collection_enabled' => ((bool) $field->collection_enabled || $workingEnabled) && (! $sensitive || $this->access->healthCollectionEnabled()),
            'availability_status' => $field->availability_status,
            'clarification_required' => $configured ? null : $field->clarification_required,
            'pending_message' => $pendingMessage,
            'supports_not_applicable' => $configured && $field->source_type === 'profiling' && ! (bool) $field->is_required,
            'source_type' => $field->source_type,
            'source_column' => $field->source_column,
            'can_view' => $canView,
            'can_edit' => $canEdit,
        ];
    }

    private function categoryKeyOf(ProfilingFieldDefinition $field): ?string
    {
        $category = $field->category;

        return $category instanceof ProfilingCategory ? $category->category_key : null;
    }
}
