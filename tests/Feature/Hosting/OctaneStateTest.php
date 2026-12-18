<?php

use App\Http\Middleware\StartSessionWhenNeeded;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/*
| Octane answers many requests with one copy of the application. A static property or a static variable keeps its
| value from one visitor to the next. If one is really meant to live that long, name it here with the reason.
*/
const STATE_THAT_MAY_STAY = [];

it('keeps no state in static properties or static variables between requests', function () {
    $found = [];

    foreach (File::allFiles(app_path()) as $file) {
        $class = new ReflectionClass('App\\'.Str::of($file->getRelativePathname())->before('.php')->replace('/', '\\'));

        foreach ($class->getProperties(ReflectionProperty::IS_STATIC) as $property) {
            if (str_starts_with($property->class, 'App\\')) {
                $found[] = "{$property->class}::\${$property->name}";
            }
        }

        foreach ($class->getMethods() as $method) {
            if (str_starts_with($method->class, 'App\\')) {
                foreach (array_keys($method->getStaticVariables()) as $name) {
                    $found[] = "{$method->class}::{$method->name}() static \${$name}";
                }
            }
        }
    }

    expect(array_values(array_diff(array_unique($found), STATE_THAT_MAY_STAY)))->toBe([]);
});

/*
| The middleware that starts sessions is one object for many requests too. A property of its own would be shared by
| every visitor, so what it has to know about a request is passed from method to method.
*/
it('keeps nothing about a request on the middleware that starts sessions', function () {
    $own = array_filter(
        (new ReflectionClass(StartSessionWhenNeeded::class))->getProperties(),
        fn (ReflectionProperty $property): bool => $property->class === StartSessionWhenNeeded::class,
    );

    expect($own)->toBe([]);
});
