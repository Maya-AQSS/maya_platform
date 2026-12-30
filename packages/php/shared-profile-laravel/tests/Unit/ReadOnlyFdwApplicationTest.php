<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Support\Facades\Schema;
use Maya\Profile\Models\ReadOnlyFdwApplication;

/** Default table ('applications') subclass. */
function makeApplicationModel(): ReadOnlyFdwApplication
{
    return new class extends ReadOnlyFdwApplication {};
}

#[Table('v_portal_applications')]
class ApplicationWithTableAttribute extends ReadOnlyFdwApplication {}

class ApplicationWithTableProperty extends ReadOnlyFdwApplication
{
    protected $table = 'v_app_applications';
}

// ---------------------------------------------------------------------------
// UPDATED_AT = null (FDW views carry no updated_at column)
// ---------------------------------------------------------------------------

it('has UPDATED_AT constant set to null', function (): void {
    expect(ReadOnlyFdwApplication::UPDATED_AT)->toBeNull();
});

it('does not touch updated_at when saving (the view has no such column)', function (): void {
    Schema::create('applications', function ($table): void {
        $table->id();
        $table->string('slug');
        $table->timestamp('created_at')->nullable();
    });

    $model = makeApplicationModel()->forceFill(['slug' => 'dms']);
    $model->save();
    $model->forceFill(['slug' => 'logs'])->save();

    expect($model->fresh()->only('slug'))->toBe(['slug' => 'logs']);
});

// ---------------------------------------------------------------------------
// $guarded = ['*'] — model is read-only, mass-assignment is fully blocked
// ---------------------------------------------------------------------------

it('has guarded set to ["*"] (fully guarded)', function (): void {
    $model = makeApplicationModel();

    expect($model->getGuarded())->toBe(['*']);
});

it('rejects mass assignment', function (): void {
    expect(fn () => makeApplicationModel()->fill(['slug' => 'dms']))->toThrow(MassAssignmentException::class);
});

// ---------------------------------------------------------------------------
// created_at cast to datetime
// ---------------------------------------------------------------------------

it('casts created_at as datetime', function (): void {
    $model = makeApplicationModel();
    $casts  = $model->getCasts();

    expect($casts)->toHaveKey('created_at')
        ->and($casts['created_at'])->toBe('datetime');
});

// ---------------------------------------------------------------------------
// Default table is 'applications'
// ---------------------------------------------------------------------------

it('uses "applications" as the default table name', function (): void {
    // Instantiate through a subclass that does NOT override $table.
    $model = new class extends ReadOnlyFdwApplication {};

    expect($model->getTable())->toBe('applications');
});

// ---------------------------------------------------------------------------
// Table is configurable via subclass override
// ---------------------------------------------------------------------------

it('allows subclasses to override the table name', function (string $class, string $table): void {
    expect((new $class)->getTable())->toBe($table)
        ->and((new $class)->getGuarded())->toBe(['*']);
})->with([
    'attribute' => [ApplicationWithTableAttribute::class, 'v_portal_applications'],
    'property' => [ApplicationWithTableProperty::class, 'v_app_applications'],
]);

// ---------------------------------------------------------------------------
// No relations defined on the abstract model itself
// ---------------------------------------------------------------------------

it('defines no Eloquent relations on the base abstract model', function (): void {
    $model = makeApplicationModel();

    // Reflect the concrete anonymous class; base class should have no public
    // methods whose name starts with a lowercase letter and returns a Relation.
    $baseMethods = (new ReflectionClass(ReadOnlyFdwApplication::class))->getMethods(ReflectionMethod::IS_PUBLIC);

    $relationMethods = array_filter($baseMethods, function (ReflectionMethod $m): bool {
        // Skip Eloquent framework methods — only look at methods declared directly
        // on ReadOnlyFdwApplication, not inherited from Model.
        return $m->getDeclaringClass()->getName() === ReadOnlyFdwApplication::class
            && ! str_starts_with($m->getName(), '__');
    });

    expect($relationMethods)->toBeEmpty();
});
