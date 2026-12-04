# PhpObfuscator

[![CI](https://github.com/GLOBUS-studio/PhpObfuscator/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/GLOBUS-studio/PhpObfuscator/actions/workflows/ci.yml)
[![Latest Release](https://img.shields.io/github/v/release/GLOBUS-studio/PhpObfuscator?include_prereleases&sort=semver)](https://github.com/GLOBUS-studio/PhpObfuscator/releases)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![Tested on PHP 8.3 - 8.5](https://img.shields.io/badge/PHP-8.3%20%7C%208.4%20%7C%208.5-777BB4?logo=php&logoColor=white)](.github/workflows/ci.yml)
[![PHPUnit](https://img.shields.io/badge/tested%20with-PHPUnit-brightgreen.svg)](https://phpunit.de/)

A token-based PHP source code obfuscator. Renames identifiers, encodes string
literals and minifies whitespace, all driven by PHP's own tokenizer rather than
brittle regular expressions, so the transformed code keeps its original
runtime semantics on every supported PHP version.

The obfuscator is tested in CI on the minimum and maximum supported PHP
versions (8.3 and 8.5).

## Why another obfuscator?

Most PHP obfuscators on the open web rely on regular expressions. They break
on namespaced code, on complex string interpolation, on constructor property
promotion and on anything that does not fit a simple textual pattern. This
library walks the official `PhpToken` stream and rewrites identifiers using
the same lexical context the engine itself uses, which makes the result
predictable and safe to ship.

## Features

- Token-based identifier rewriting (variables, functions, classes,
  interfaces, traits, enums, methods, properties, class and global
  constants).
- Constructor property promotion, `readonly`, `enum`, `match`, arrow
  functions, nullsafe operator, named arguments and attributes are all
  recognised.
- Optional Base64 encoding of string literals (skipped automatically inside
  constant expressions where PHP requires literal values).
- Optional comment stripping and whitespace minification driven by a second
  tokenizer pass, so the output is guaranteed to remain parseable.
- Optional `eval(base64_decode(...))` wrapping for an extra layer of
  protection.
- Deterministic PRNG seed for reproducible builds.
- Inspection of the rename table via `getNameMap()`.
- Bundled `php-obfuscate` CLI binary.

## Installation

```bash
composer require globus-studio/php-obfuscator
```

## Quick start

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use GLOBUSstudio\PhpObfuscator\Obfuscator;
use GLOBUSstudio\PhpObfuscator\Options;

$obfuscator = new Obfuscator();

echo $obfuscator->obfuscate(<<<'PHP'
<?php
function greet(string $name): string {
    return "Hello, $name";
}
echo greet('Ada');
PHP);
```

The output is a self-contained `<?php eval(base64_decode("..."));` payload that
prints `Hello, Ada` when executed.

## Library API

### `Obfuscator`

```php
$obfuscator = new Obfuscator(new Options(seed: 42));

$code = $obfuscator->obfuscate('<?php echo 1 + 1;');
$code = $obfuscator->obfuscateFile(__DIR__ . '/src/in.php');
$obfuscator->obfuscateFileTo(__DIR__ . '/src/in.php', __DIR__ . '/build/out.php');

$map = $obfuscator->getNameMap();
// [
//     'variables'  => ['userName' => 'vAbCdEfG', ...],
//     'functions'  => [...],
//     'classes'    => [...],
//     'methods'    => [...],
//     'properties' => [...],
//     'constants'  => [...],
// ]
```

### `Options`

`Options` is an immutable value object. All flags default to `true`.

| Option                | Default | Description                                                                       |
|-----------------------|--------:|-----------------------------------------------------------------------------------|
| `obfuscateVariables`  |  `true` | Rename local variables (superglobals and `$this` are always preserved).           |
| `obfuscateFunctions`  |  `true` | Rename user-defined function declarations and their call sites.                   |
| `obfuscateClasses`    |  `true` | Rename classes, interfaces, traits and enums and every reference to them.        |
| `obfuscateMethods`    |  `true` | Rename methods (magic methods such as `__construct` are kept untouched).         |
| `obfuscateProperties` |  `true` | Rename properties, including promoted constructor parameters and static props.   |
| `obfuscateConstants`  |  `true` | Rename `const`, class constants, enum cases and `define()` constants.            |
| `encodeStrings`       |  `true` | Replace string literals with `base64_decode('...')` calls.                       |
| `removeComments`      |  `true` | Strip `//`, `#` and `/* ... */` comments.                                        |
| `removeWhitespace`    |  `true` | Minify whitespace.                                                                |
| `wrapWithEval`        |  `true` | Wrap the final payload in `<?php eval(base64_decode('...'));`.                   |
| `minNameLength`       |     `6` | Minimum length of the random part of a generated identifier (prefix excluded).   |
| `maxNameLength`       |    `12` | Maximum length of the random part of a generated identifier (prefix excluded).   |
| `seed`                |  `null` | Optional PRNG seed for deterministic, reproducible output.                        |

```php
use GLOBUSstudio\PhpObfuscator\Options;

$options = new Options(
    encodeStrings: false,
    wrapWithEval: false,
    seed: 12345,
);

$options = Options::fromArray(['wrapWithEval' => false]);
$options = $options->with(['seed' => 7]);
```

### Selective obfuscation

```php
use GLOBUSstudio\PhpObfuscator\Obfuscator;
use GLOBUSstudio\PhpObfuscator\Options;

// Public API stays callable from the outside while the internals are scrambled.
$opts = new Options(
    obfuscateClasses:  false,
    obfuscateMethods:  false,
    obfuscateFunctions: false,
);

echo (new Obfuscator($opts))->obfuscate(file_get_contents('Library.php'));
```

## CLI

```text
Usage: php-obfuscate [options] <input.php> [output.php]

Reads PHP source from <input.php> (or `-` for STDIN), obfuscates it and writes
the result to <output.php> (or STDOUT when omitted).

Options:
  --no-eval-wrap         Do not wrap output in eval(base64_decode(...))
  --no-strings           Skip string literal Base64 encoding
  --no-minify            Preserve original whitespace
  --no-comments          Keep comments (default strips them)
  --keep-variables       Do not rename variables
  --keep-functions       Do not rename functions
  --keep-classes         Do not rename classes
  --keep-methods         Do not rename methods
  --keep-properties      Do not rename properties
  --keep-constants       Do not rename constants
  --seed=<int>           Use a deterministic PRNG seed
  -h, --help             Show this help text
  -V, --version          Print library version
```

Examples:

```bash
vendor/bin/php-obfuscate src/Acme/Service.php build/Service.php
cat src/Acme/Service.php | vendor/bin/php-obfuscate - > build/Service.php
vendor/bin/php-obfuscate --keep-classes --seed=1 src/Service.php
```

## What is preserved by design

- `$this` and every PHP superglobal (`$_SERVER`, `$_GET`, ...).
- Magic methods (`__construct`, `__toString`, `__invoke`, ...).
- Built-in PHP functions, classes, traits and interfaces. The obfuscator only
  renames identifiers it has previously seen *declared* in the input, so
  references to anything from the standard library or third-party packages
  remain untouched.
- String literals appearing in constant-expression positions (class
  constants, enum case values, default parameter values, top-level `const`
  initializers) are never wrapped in `base64_decode(...)`, because PHP
  requires those positions to be literal expressions.

## Limitations

- Namespaced symbol names that appear as `T_NAME_QUALIFIED` or
  `T_NAME_FULLY_QUALIFIED` tokens are not rewritten. If you need to obfuscate
  namespaced classes, the obfuscator must be applied to a single-namespace
  file at a time.
- Symbols referred to by runtime-only strings cannot be followed: variable
  functions (`$fn = 'name'; $fn()`), string/array callables passed to
  `call_user_func()`, `compact()` / `extract()` variable names, and dynamic
  member access (`$obj->$name`). Apply the obfuscator to code that does not
  build symbol names at runtime.
- Member accesses are renamed by bare name across the whole input. A declared
  property or method therefore also renames a same-named member on an external
  object (for example a `stdClass` returned by `json_decode()`), and overriding
  a method inherited from a non-obfuscated class breaks. Use
  `obfuscateProperties: false` / `obfuscateMethods: false` for such code.
- Named arguments are matched to renamed parameters only when the call target
  is a function, method, constructor or attribute declared in the same input.
  Labels for external callables are left untouched (safe), but named arguments
  passed to closures or dynamic callables cannot be matched and will break.
- The obfuscator works at the source level. It is a deterrent that raises
  the cost of casual reverse engineering, not a cryptographic protection.
  Anyone able to run your code can trivially recover the runtime behaviour.

## Development

```bash
composer install
vendor/bin/phpunit
```

The bundled CI workflow runs the test suite on Ubuntu against PHP 8.3 and 8.5.

## License

[MIT](LICENSE).
