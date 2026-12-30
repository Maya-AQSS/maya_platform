<?php

declare(strict_types=1);

namespace Maya\Translations\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Fila de traducción polimórfica.
 *
 * @property string $translatable_type
 * @property string $translatable_id
 * @property string $field
 * @property string $locale
 * @property string $value
 */
#[Table('translations')]
#[Fillable(['translatable_type', 'translatable_id', 'field', 'locale', 'value'])]
final class Translation extends Model
{
    /**
     * @return MorphTo<Model, $this>
     */
    public function translatable(): MorphTo
    {
        return $this->morphTo();
    }
}
