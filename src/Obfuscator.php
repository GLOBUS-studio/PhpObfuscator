<?php

declare(strict_types=1);

namespace GLOBUSstudio\PhpObfuscator;

use GLOBUSstudio\PhpObfuscator\Exception\ObfuscationException;
use PhpToken;

/**
 * Token-based PHP source code obfuscator.
 *
 * The obfuscator parses input through PHP's own tokenizer and rewrites
 * identifiers it has previously seen declared in the input. Built-in
 * functions, classes, traits and superglobals are therefore guaranteed to be
 * left untouched, which keeps the obfuscated payload runnable on every
 * supported PHP version (8.3 - 8.5).
 */
final class Obfuscator
{
    /**
     * Variable names that must always remain intact: the magic `$this`
     * pseudo-variable and the full list of PHP superglobals.
     */
    private const RESERVED_VARIABLES = [
        'this' => true,
        'GLOBALS' => true,
        '_SERVER' => true,
        '_GET' => true,
        '_POST' => true,
        '_FILES' => true,
        '_COOKIE' => true,
        '_SESSION' => true,
        '_REQUEST' => true,
        '_ENV' => true,
        'http_response_header' => true,
        'argc' => true,
        'argv' => true,
        'php_errormsg' => true,
        'value' => true, // implicit $value in PHP 8.4+ property set-hooks
    ];

    /**
     * Method names that PHP treats specially. Renaming them would break
     * runtime semantics.
     */
    private const RESERVED_METHODS = [
        '__construct' => true,
        '__destruct' => true,
        '__call' => true,
        '__callstatic' => true,
        '__get' => true,
        '__set' => true,
        '__isset' => true,
        '__unset' => true,
        '__sleep' => true,
        '__wakeup' => true,
        '__serialize' => true,
        '__unserialize' => true,
        '__tostring' => true,
        '__invoke' => true,
        '__set_state' => true,
        '__clone' => true,
        '__debuginfo' => true,
    ];

    /**
     * PHP keywords that may legally appear after the `class`/`new`/`extends`
     * keyword as a name and must therefore never be obfuscated as classes.
     */
    private const RESERVED_TYPE_NAMES = [
        'self' => true,
        'static' => true,
        'parent' => true,
        'true' => true,
        'false' => true,
        'null' => true,
    ];

    private Options $options;
    private NameGenerator $names;
    private SymbolTable $symbols;
    /** @var array<string, true> */
    private array $promotedProperties = [];
    /**
     * Declared parameter names per callable, used to rename named-argument
     * labels only when the target is known.
     *
     * @var array{function:array<string,array<string,true>>,method:array<string,array<string,true>>,constructor:array<string,array<string,true>>}
     */
    private array $parameterNames = ['function' => [], 'method' => [], 'constructor' => []];

    public function __construct(?Options $options = null, ?NameGenerator $names = null)
    {
        $this->options = $options ?? new Options();
        $this->names = $names ?? new NameGenerator(
            $this->options->minNameLength,
            $this->options->maxNameLength,
            $this->options->seed,
        );
        $this->symbols = new SymbolTable();
    }

    public function getOptions(): Options
    {
        return $this->options;
    }

    /**
     * @return array<string, array<string, string|null>>
     */
    public function getNameMap(): array
    {
        return $this->symbols->all();
    }

    /**
     * Obfuscate a PHP source string and return the new source.
     */
    public function obfuscate(string $code): string
    {
        if (trim($code) === '') {
            return '';
        }

        try {
            $tokens = PhpToken::tokenize("<?php\n" . $code, TOKEN_PARSE);
            $injectedTag = true;
        } catch (\ParseError $e) {
            try {
                $tokens = PhpToken::tokenize($code, TOKEN_PARSE);
                $injectedTag = false;
            } catch (\ParseError $e2) {
                throw new ObfuscationException(
                    'Failed to parse PHP code: ' . $e2->getMessage(),
                    0,
                    $e2,
                );
            }
        }

        // Reset the symbol table for every call so the obfuscator instance is
        // safely reusable.
        $this->symbols = new SymbolTable();
        $this->promotedProperties = [];

        $pairs       = $this->matchBracketPairs($tokens);
        $braceRoles  = $this->computeBraceRoles($tokens, $pairs);
        $this->parameterNames = $this->collectParameterNames($tokens, $braceRoles, $pairs);
        $annotations = $this->collectDeclarations($tokens, $braceRoles, $pairs);

        $this->assignNames();

        $output = $this->rewrite($tokens, $annotations);

        if ($this->options->removeComments || $this->options->removeWhitespace) {
            $output = $this->postProcess($output);
        }

        if ($this->options->wrapWithEval) {
            // Preserve leading inline HTML outside the eval wrapper so that
            // mixed HTML/PHP templates keep outputting their leading text.
            $leadingHtml = '';
            if (preg_match('/^(.*?)<\?/s', $output, $m)) {
                $leadingHtml = $m[1];
                $output = substr($output, strlen($leadingHtml));
            }
            $isEchoTag = (bool) preg_match('/^\s*<\?=/', $output);
            $body = preg_replace('/^\s*<\?(php\s*|=\s*)?/', '', $output, 1) ?? $output;
            if ($isEchoTag) {
                $body = 'echo ' . $body;
            }
            // `eval()` does not recognise `<?=` inside the code it compiles,
            // so turn any remaining short echo tags into full open tags.
            $body = $this->normalizeInnerEchoTags($body);
            $output = $leadingHtml . '<?php eval(base64_decode("' . base64_encode($body) . '"));';
        }

        if ($injectedTag && !$this->options->wrapWithEval) {
            $output = preg_replace('/^\s*<\?(php\s*|=\s*)?/', '', $output, 1) ?? $output;
        }

        return $output;
    }

    /**
     * Read a file from disk, obfuscate its contents and return the result.
     */
    public function obfuscateFile(string $path): string
    {
        if (!is_file($path)) {
            throw new ObfuscationException("File not found: $path");
        }
        $code = @file_get_contents($path);
        if ($code === false) {
            throw new ObfuscationException("Failed to read file: $path");
        }
        return $this->obfuscate($code);
    }

    /**
     * Obfuscate a file and write the result to a target path. The target
     * directory is created automatically when missing.
     */
    public function obfuscateFileTo(string $source, string $target): void
    {
        $output = $this->obfuscateFile($source);

        $dir = dirname($target);
        if ($dir !== '' && !is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new ObfuscationException("Failed to create directory: $dir");
        }

        if (@file_put_contents($target, $output) === false) {
            throw new ObfuscationException("Failed to write file: $target");
        }
    }

    // ------------------------------------------------------------------
    //  Internal pipeline
    // ------------------------------------------------------------------

    /**
     * Match `()`, `[]` and `{}` pairs while ignoring opening braces that
     * belong to interpolation (`{$var}` and `${var}`) inside strings.
     *
     * @param PhpToken[] $tokens
     * @return array<int, int>  position of opener mapped to position of closer (and vice versa)
     */
    private function matchBracketPairs(array $tokens): array
    {
        $pairs = [];
        $stack = [];
        $interpDepth = 0;

        foreach ($tokens as $i => $t) {
            $id   = $t->id;
            $text = $t->text;

            if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $interpDepth++;
                continue;
            }

            if ($text === '}' && $id === ord('}')) {
                if ($interpDepth > 0) {
                    $interpDepth--;
                    continue;
                }
                if ($stack !== []) {
                    $open = array_pop($stack);
                    $pairs[$open] = $i;
                    $pairs[$i] = $open;
                }
                continue;
            }

            if ($id === ord('{') || $id === ord('(') || $id === ord('[') || $id === T_ATTRIBUTE) {
                $stack[] = $i;
                continue;
            }

            if ($id === ord(')') || $id === ord(']')) {
                if ($stack !== []) {
                    $open = array_pop($stack);
                    $pairs[$open] = $i;
                    $pairs[$i] = $open;
                }
            }
        }

        return $pairs;
    }

    /**
     * For every `{` token decide whether it opens a class body, a function
     * body or a generic block. The result is keyed by token index.
     *
     * @param PhpToken[]        $tokens
     * @param array<int, int>   $pairs
     * @return array<int, string>
     */
    private function computeBraceRoles(array $tokens, array $pairs): array
    {
        $roles = [];
        $count = count($tokens);

        foreach ($tokens as $i => $t) {
            if ($t->id === T_CLASS) {
                // `Foo::class` — not a declaration.
                $prev = $this->prevSignificant($tokens, $i);
                if ($prev !== null && $tokens[$prev]->id === T_DOUBLE_COLON) {
                    continue;
                }
            }

            if ($t->id === T_CLASS || $t->id === T_INTERFACE || $t->id === T_TRAIT) {
                $brace = $this->findNextRealBrace($tokens, $i + 1);
                if ($brace !== null) {
                    $roles[$brace] = 'class';
                }
                continue;
            }

            if ($t->id === T_ENUM) {
                $brace = $this->findNextRealBrace($tokens, $i + 1);
                if ($brace !== null) {
                    $roles[$brace] = 'enum';
                }
                continue;
            }

            if ($t->id === T_FUNCTION) {
                // Locate `(` at the start of the parameter list.
                $j = $this->skipTrivia($tokens, $i + 1);
                if ($j < $count && $tokens[$j]->text === '&') {
                    $j = $this->skipTrivia($tokens, $j + 1);
                }
                if ($j < $count && $tokens[$j]->id === T_STRING) {
                    $j = $this->skipTrivia($tokens, $j + 1);
                }
                if ($j < $count && $tokens[$j]->id === ord('(') && isset($pairs[$j])) {
                    $closeParen = $pairs[$j];
                    $brace = $this->findNextRealBrace($tokens, $closeParen + 1);
                    if ($brace !== null) {
                        $roles[$brace] = 'function';
                    }
                }
            }
        }

        return $roles;
    }

    /**
     * Collect parameter names of every function, method and constructor
     * declared in the token stream. Named arguments can then be renamed only
     * when their call target is known to be one of these callables.
     *
     * @param PhpToken[]         $tokens
     * @param array<int, string> $braceRoles
     * @param array<int, int>    $pairs
     * @return array{function:array<string,array<string,true>>,method:array<string,array<string,true>>,constructor:array<string,array<string,true>>}
     */
    private function collectParameterNames(array $tokens, array $braceRoles, array $pairs): array
    {
        $maps = ['function' => [], 'method' => [], 'constructor' => []];
        /** @var list<string> $contextStack */
        $contextStack = [];
        /** @var list<string> $classStack */
        $classStack = [];
        $interpDepth = 0;
        $pendingClassName = null;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];

            if ($t->id === T_CURLY_OPEN || $t->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $interpDepth++;
                continue;
            }
            if ($t->text === '}' && $t->id === ord('}')) {
                if ($interpDepth > 0) {
                    $interpDepth--;
                    continue;
                }
                $role = array_pop($contextStack);
                if ($role === 'class' || $role === 'enum') {
                    array_pop($classStack);
                }
                continue;
            }
            if ($t->id === ord('{')) {
                $role = $braceRoles[$i] ?? 'block';
                $contextStack[] = $role;
                if ($role === 'class' || $role === 'enum') {
                    $classStack[] = $pendingClassName ?? '';
                    $pendingClassName = null;
                }
                continue;
            }

            if ($t->id === T_CLASS) {
                $prev = $this->prevSignificant($tokens, $i);
                if ($prev !== null && $tokens[$prev]->id === T_DOUBLE_COLON) {
                    continue; // Foo::class
                }
            }

            if (
                $t->id === T_CLASS
                || $t->id === T_INTERFACE
                || $t->id === T_TRAIT
                || $t->id === T_ENUM
            ) {
                $nameIdx = $this->nextSignificant($tokens, $i);
                $pendingClassName = ($nameIdx !== null && $tokens[$nameIdx]->id === T_STRING)
                    ? $tokens[$nameIdx]->text
                    : null;
                continue;
            }

            if ($t->id !== T_FUNCTION) {
                continue;
            }

            $prev = $this->prevSignificant($tokens, $i);
            if ($prev !== null && $tokens[$prev]->id === T_USE) {
                continue; // use function Foo\bar;
            }

            $j = $this->skipTrivia($tokens, $i + 1);
            if ($j < $count && $tokens[$j]->text === '&') {
                $j = $this->skipTrivia($tokens, $j + 1);
            }
            if ($j >= $count || $tokens[$j]->id !== T_STRING) {
                continue; // closure
            }
            $functionName = $tokens[$j]->text;

            $open = $this->skipTrivia($tokens, $j + 1);
            if (
                $open >= $count
                || $tokens[$open]->id !== ord('(')
                || !isset($pairs[$open])
            ) {
                continue;
            }

            $params = $this->parameterNamesBetween($tokens, $open, $pairs[$open]);
            $inClass = $contextStack !== []
                && in_array(end($contextStack), ['class', 'enum'], true);

            if ($inClass) {
                $key = strtolower($functionName);
                $maps['method'][$key] = ($maps['method'][$key] ?? []) + $params;
                if ($key === '__construct' && $classStack !== []) {
                    $className = strtolower((string) end($classStack));
                    if ($className !== '') {
                        $maps['constructor'][$className] =
                            ($maps['constructor'][$className] ?? []) + $params;
                    }
                }
            } else {
                $key = strtolower($functionName);
                $maps['function'][$key] = ($maps['function'][$key] ?? []) + $params;
            }
        }

        return $maps;
    }

    /**
     * @param PhpToken[] $tokens
     * @return array<string, true>
     */
    private function parameterNamesBetween(array $tokens, int $open, int $close): array
    {
        $params = [];
        $depth = 0;
        for ($i = $open + 1; $i < $close; $i++) {
            $t = $tokens[$i];
            if (
                $t->id === ord('(')
                || $t->id === ord('[')
                || $t->id === ord('{')
                || $t->id === T_ATTRIBUTE
            ) {
                $depth++;
                continue;
            }
            if ($t->id === ord(')') || $t->id === ord(']') || $t->id === ord('}')) {
                if ($depth > 0) {
                    $depth--;
                }
                continue;
            }
            if ($t->id === T_VARIABLE && $depth === 0) {
                $params[ltrim($t->text, '$')] = true;
            }
        }
        return $params;
    }

    /**
     * Walk the token stream and record every user-declared identifier in the
     * symbol table. The returned array maps token index to per-token
     * annotations consumed by the rewrite phase.
     *
     * @param PhpToken[]            $tokens
     * @param array<int, string>    $braceRoles
     * @param array<int, int>       $pairs
     * @return array<int, array{kind:string, name:string}>
     */
    private function collectDeclarations(array $tokens, array $braceRoles, array $pairs): array
    {
        /** @var array<int, array{kind:string, name:string}> $annotations */
        $annotations = [];
        /** @var list<string> $contextStack */
        $contextStack = [];
        /** @var list<string> $parenStack */
        $parenStack   = [];
        /** @var list<array{0:string,1:string}|null> $callTargets */
        $callTargets  = [];
        $parenDepth   = 0;
        $interpDepth  = 0;
        $attrDepth    = 0;
        $attrParens   = 0;
        $expectAttributeName = false;
        $nextParenIsFuncParams = false;
        $globalConstExpr       = false;
        $pendingConstName      = false;
        $count        = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];

            // Track interpolation so braces inside strings do not mess up the
            // brace stack.
            if ($t->id === T_CURLY_OPEN || $t->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $interpDepth++;
                continue;
            }
            if ($t->text === '}' && $t->id === ord('}')) {
                if ($interpDepth > 0) {
                    $interpDepth--;
                    continue;
                }
                array_pop($contextStack);
                continue;
            }
            if ($t->id === ord('{')) {
                $contextStack[] = $braceRoles[$i] ?? 'block';
                continue;
            }
            if ($t->id === ord('(')) {
                $callTarget = null;
                $prevIdx = $this->prevSignificant($tokens, $i);
                if ($prevIdx !== null && $tokens[$prevIdx]->id === T_STRING) {
                    $callName = $tokens[$prevIdx]->text;
                    $beforeIdx = $this->prevSignificant($tokens, $prevIdx);
                    $before = $beforeIdx !== null ? $tokens[$beforeIdx] : null;
                    if ($attrDepth > 0 && $attrParens === 0) {
                        $callTarget = ['constructor', $callName];
                    } elseif ($before !== null && $before->id === T_NEW) {
                        $callTarget = ['constructor', $callName];
                    } elseif (
                        $before !== null
                        && (
                            $before->id === T_OBJECT_OPERATOR
                            || $before->id === T_NULLSAFE_OBJECT_OPERATOR
                            || $before->id === T_DOUBLE_COLON
                        )
                    ) {
                        $callTarget = ['method', $callName];
                    } elseif ($before === null || $before->id !== T_FUNCTION) {
                        $callTarget = ['function', $callName];
                    }
                }
                $callTargets[] = $callTarget;

                if ($attrDepth > 0) {
                    $attrParens++;
                    $expectAttributeName = false;
                }
                $parenDepth++;
                $parenStack[] = $nextParenIsFuncParams ? 'funcParams' : 'other';
                $nextParenIsFuncParams = false;
                continue;
            }
            if ($t->id === ord(')')) {
                if ($attrDepth > 0 && $attrParens > 0) {
                    $attrParens--;
                }
                if ($parenDepth > 0) {
                    $parenDepth--;
                }
                array_pop($parenStack);
                array_pop($callTargets);
                continue;
            }
            if ($t->id === T_ATTRIBUTE) {
                $attrDepth++;
                $attrParens = 0;
                $expectAttributeName = true;
                continue;
            }
            if ($t->id === ord(']')) {
                if (isset($pairs[$i]) && $tokens[$pairs[$i]]->id === T_ATTRIBUTE) {
                    if ($attrDepth > 0) {
                        $attrDepth--;
                    }
                    $attrParens = 0;
                    $expectAttributeName = false;
                }
                continue;
            }
            if ($t->id === ord(',')) {
                // Attribute group separator: `#[First, Second]`.
                if ($attrDepth > 0 && $attrParens === 0) {
                    $expectAttributeName = true;
                }
                // Multi-declarator const: const A = 1, B = 2;
                if ($globalConstExpr) {
                    $pendingConstName = true;
                }
            }
            if ($t->id === ord(';')) {
                $globalConstExpr = false;
                $pendingConstName = false;
                continue;
            }

            $inClassBody = $contextStack !== [] && in_array(end($contextStack), ['class', 'enum'], true);
            $inEnumBody  = $contextStack !== [] && end($contextStack) === 'enum';

            // Mark constant string literals appearing in constant-expression
            // contexts so the rewriter does not replace them with a runtime
            // function call.
            if ($t->id === T_CONSTANT_ENCAPSED_STRING) {
                $noEncode = false;
                if ($inClassBody && $parenDepth === 0) {
                    $noEncode = true;
                } elseif ($parenStack !== [] && end($parenStack) === 'funcParams') {
                    $noEncode = true;
                } elseif ($globalConstExpr) {
                    $noEncode = true;
                } elseif ($attrDepth > 0) {
                    $noEncode = true;
                }
                if ($noEncode) {
                    $annotations[$i] = ($annotations[$i] ?? []) + ['kind' => 'literal_no_encode', 'name' => ''];
                }
                // fall through to normal processing below; string literal
                // handling for define() is done when we see the T_STRING.
            }

            if ($t->id === T_FUNCTION || $t->id === T_FN) {
                // 'use function foo;' import — not a declaration.
                if ($t->id === T_FUNCTION) {
                    $prevIdx = $this->prevSignificant($tokens, $i);
                    if ($prevIdx !== null && $tokens[$prevIdx]->id === T_USE) {
                        continue;
                    }
                }
                $nextParenIsFuncParams = true;
            }

            if ($t->id === T_CONST) {
                // 'use const FOO;' import — not a declaration.
                $prevIdx = $this->prevSignificant($tokens, $i);
                if ($prevIdx === null || $tokens[$prevIdx]->id !== T_USE) {
                    $globalConstExpr = true;
                    $pendingConstName = true;
                }
            }

            if ($t->id === T_VARIABLE) {
                $name = ltrim($t->text, '$');

                // Variable-variable marker `$` in `$$var` has an empty name
                // and must never be renamed.
                if ($name === '') {
                    continue;
                }

                // `Foo::$bar` and `$obj::$bar` are static property accesses
                // and must use the property map, not the variable map.
                $prevIdx = $this->prevSignificant($tokens, $i);
                if ($prevIdx !== null && $tokens[$prevIdx]->id === T_DOUBLE_COLON) {
                    $this->symbols->declare(SymbolTable::KIND_PROPERTY, $name);
                    $annotations[$i] = ['kind' => SymbolTable::KIND_PROPERTY, 'name' => $name];
                    continue;
                }

                $isProperty = false;
                $isPromoted = false;
                if ($inClassBody) {
                    if ($parenDepth === 0) {
                        $isProperty = true;
                    } elseif ($this->isPromotedProperty($tokens, $i)) {
                        $isProperty = true;
                        $isPromoted = true;
                    }
                }

                if ($isProperty) {
                    $this->symbols->declare(SymbolTable::KIND_PROPERTY, $name);
                    $annotations[$i] = ['kind' => SymbolTable::KIND_PROPERTY, 'name' => $name];
                    if ($isPromoted) {
                        $this->promotedProperties[$name] = true;
                        // Register the parameter name in the variable map too,
                        // so named-argument labels resolve to the same rename.
                        $this->symbols->declare(SymbolTable::KIND_VARIABLE, $name);
                    }
                    continue;
                }

                // Plain variable — skip reserved names ($this, superglobals,
                // implicit $value in property hooks, etc.).
                if (isset(self::RESERVED_VARIABLES[$name])) {
                    continue;
                }

                $this->symbols->declare(SymbolTable::KIND_VARIABLE, $name);
                $annotations[$i] = ['kind' => SymbolTable::KIND_VARIABLE, 'name' => $name];
                continue;
            }

            if ($t->id === T_STRING) {
                // Determine context by looking at the previous and next
                // significant tokens.
                $prevIdx = $this->prevSignificant($tokens, $i);
                $nextIdx = $this->nextSignificant($tokens, $i);
                $prev    = $prevIdx !== null ? $tokens[$prevIdx] : null;
                $next    = $nextIdx !== null ? $tokens[$nextIdx] : null;

                // `#[AttributeName]` — the leading identifier inside an
                // attribute group is a class reference.
                if ($attrDepth > 0 && $attrParens === 0 && $expectAttributeName) {
                    $annotations[$i] = ['kind' => SymbolTable::KIND_CLASS, 'name' => $t->text];
                    $expectAttributeName = false;
                    continue;
                }

                // Named argument label. Rename it only when the call target is
                // declared in this input and exposes a parameter of that name;
                // otherwise leave it for external callables.
                if (
                    $next !== null
                    && $next->id === ord(':')
                    && $prev !== null
                    && ($prev->id === ord('(') || $prev->id === ord(','))
                ) {
                    $callTarget = $callTargets !== [] ? end($callTargets) : null;
                    if ($callTarget !== null) {
                        [$targetKind, $targetName] = $callTarget;
                        $params = $this->parameterNames[$targetKind][strtolower($targetName)] ?? null;
                        if ($params !== null && isset($params[$t->text])) {
                            $annotations[$i] = ['kind' => 'named_arg', 'name' => $t->text];
                        }
                    }
                    continue;
                }

                // Member access: do not treat as a declaration.
                if ($prev !== null && (
                    $prev->id === T_OBJECT_OPERATOR
                    || $prev->id === T_NULLSAFE_OBJECT_OPERATOR
                    || $prev->id === T_DOUBLE_COLON
                )) {
                    $annotations[$i] = ['kind' => 'member_access', 'name' => $t->text];
                    continue;
                }

                // `function NAME(`
                if ($prev !== null && $prev->id === T_FUNCTION) {
                    // `use function Foo\bar;` — the T_STRING after T_FUNCTION is
                    // a namespace segment, not a declaration.
                    $beforeFunction = $this->prevSignificant($tokens, $prevIdx);
                    if (
                        $beforeFunction !== null
                        && $tokens[$beforeFunction]->id === T_USE
                    ) {
                        continue;
                    }
                    if ($inClassBody) {
                        if (!isset(self::RESERVED_METHODS[strtolower($t->text)])) {
                            $this->symbols->declare(SymbolTable::KIND_METHOD, $t->text);
                            $annotations[$i] = ['kind' => SymbolTable::KIND_METHOD, 'name' => $t->text];
                        }
                    } else {
                        $this->symbols->declare(SymbolTable::KIND_FUNCTION, $t->text);
                        $annotations[$i] = ['kind' => SymbolTable::KIND_FUNCTION, 'name' => $t->text];
                    }
                    continue;
                }

                // `class NAME` and friends
                if ($prev !== null && (
                    $prev->id === T_CLASS
                    || $prev->id === T_INTERFACE
                    || $prev->id === T_TRAIT
                    || $prev->id === T_ENUM
                )) {
                    if (!isset(self::RESERVED_TYPE_NAMES[strtolower($t->text)])) {
                        $this->symbols->declare(SymbolTable::KIND_CLASS, $t->text);
                        $annotations[$i] = ['kind' => SymbolTable::KIND_CLASS, 'name' => $t->text];
                    }
                    continue;
                }

                // `case NAME` — enum case only, not switch label
                if ($prev !== null && $prev->id === T_CASE) {
                    if (!$inEnumBody) {
                        continue;
                    }
                    $this->symbols->declare(SymbolTable::KIND_CONSTANT, $t->text);
                    $annotations[$i] = ['kind' => SymbolTable::KIND_CONSTANT, 'name' => $t->text];
                    continue;
                }

                // `const NAME` — must skip any type keywords between `const`
                // and the actual name (e.g. `const int FOO = 1`).
                if ($pendingConstName) {
                    $peekIdx = $this->nextSignificant($tokens, $i);
                    if ($peekIdx !== null) {
                        $peek = $tokens[$peekIdx];
                        if ($peek->id === ord('=') || $peek->id === ord(';')) {
                            $this->symbols->declare(SymbolTable::KIND_CONSTANT, $t->text);
                            $annotations[$i] = ['kind' => SymbolTable::KIND_CONSTANT, 'name' => $t->text];
                            $pendingConstName = false;
                            continue;
                        }
                    }
                    // Type keyword (int, string, etc.) or other non-name token — skip.
                    continue;
                }

                // `define('NAME', ...)`
                if (
                    strcasecmp($t->text, 'define') === 0
                    && $next !== null
                    && $next->id === ord('(')
                ) {
                    $argIdx = $this->skipTrivia($tokens, $nextIdx + 1);
                    if (
                        $argIdx < $count
                        && $tokens[$argIdx]->id === T_CONSTANT_ENCAPSED_STRING
                    ) {
                        $name = $this->stringLiteralValue($tokens[$argIdx]->text);
                        if ($name !== null && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1) {
                            $this->symbols->declare(SymbolTable::KIND_CONSTANT, $name);
                            $annotations[$argIdx] = ['kind' => 'define_name', 'name' => $name];
                        }
                    }
                    continue;
                }
            }
        }

        return $annotations;
    }

    /**
     * Generate fresh names for every declared symbol whose category is
     * scheduled for obfuscation.
     */
    private function assignNames(): void
    {
        // Reserve all already-declared identifiers so we never collide with
        // them during generation.
        $allNames = [];
        foreach ($this->symbols->all() as $bucket) {
            foreach (array_keys($bucket) as $name) {
                $allNames[] = $name;
            }
        }
        $this->names->reserve($allNames);
        $this->names->reserve(array_keys(self::RESERVED_VARIABLES));
        $this->names->reserve(array_keys(self::RESERVED_METHODS));
        $this->names->reserve(['self', 'static', 'parent', 'true', 'false', 'null']);

        $kindsToProcess = [
            SymbolTable::KIND_VARIABLE => ['flag' => $this->options->obfuscateVariables, 'prefix' => 'v'],
            SymbolTable::KIND_FUNCTION => ['flag' => $this->options->obfuscateFunctions, 'prefix' => 'f'],
            SymbolTable::KIND_CLASS    => ['flag' => $this->options->obfuscateClasses,   'prefix' => 'C'],
            SymbolTable::KIND_METHOD   => ['flag' => $this->options->obfuscateMethods,   'prefix' => 'm'],
            SymbolTable::KIND_PROPERTY => ['flag' => $this->options->obfuscateProperties,'prefix' => 'p'],
            SymbolTable::KIND_CONSTANT => ['flag' => $this->options->obfuscateConstants, 'prefix' => 'k'],
        ];

        foreach ($kindsToProcess as $kind => $info) {
            if (!$info['flag']) {
                continue;
            }
            foreach ($this->symbols->namesOf($kind) as $name => $existing) {
                if ($existing !== null) {
                    continue;
                }
                $this->symbols->setRename($kind, $name, $this->names->generate($info['prefix']));
            }
        }

        // A promoted constructor parameter is both a property and a local
        // variable. Both spellings must keep the same name, otherwise the
        // constructor body would reference an undefined variable.
        foreach (array_keys($this->promotedProperties) as $name) {
            if (!$this->symbols->isDeclared(SymbolTable::KIND_VARIABLE, $name)) {
                continue;
            }
            $this->symbols->setRename(
                SymbolTable::KIND_VARIABLE,
                $name,
                $this->symbols->rename(SymbolTable::KIND_PROPERTY, $name),
            );
        }
    }

    /**
     * Re-emit the token stream with renamed identifiers and (optionally)
     * Base64-encoded string literals.
     *
     * @param PhpToken[]                                                $tokens
     * @param array<int, array{kind:string, name:string}>               $annotations
     */
    private function rewrite(array $tokens, array $annotations): string
    {
        $count       = count($tokens);
        $output      = '';
        $interpDepth = 0;
        $insideString = false;

        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];

            if ($t->id === T_CURLY_OPEN || $t->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $interpDepth++;
            } elseif ($t->text === '}' && $t->id === ord('}') && $interpDepth > 0) {
                $interpDepth--;
                $output .= '}';
                continue;
            } elseif ($t->id === ord('"') && $interpDepth === 0) {
                // Toggle string context for bare double-quote delimiters that
                // appear around interpolated strings (non-interpolated strings
                // are T_CONSTANT_ENCAPSED_STRING, not bare `"` tokens).
                $insideString = !$insideString;
            }

            // Property and variable tokens
            if ($t->id === T_VARIABLE) {
                $name = ltrim($t->text, '$');

                if (isset(self::RESERVED_VARIABLES[$name])) {
                    $output .= $t->text;
                    continue;
                }

                $kind = $annotations[$i]['kind'] ?? SymbolTable::KIND_VARIABLE;
                $rename = $this->symbols->rename($kind, $name);
                $output .= $rename !== null ? '$' . $rename : $t->text;
                continue;
            }

            // String identifier rewriting
            if ($t->id === T_STRING) {
                $kind = $annotations[$i]['kind'] ?? null;

                if ($kind === 'member_access') {
                    $output .= $this->renameMemberAccess($tokens, $i, $t->text);
                    continue;
                }

                if ($kind === 'named_arg') {
                    $rename = $this->symbols->rename(SymbolTable::KIND_VARIABLE, $t->text);
                    $output .= $rename ?? $t->text;
                    continue;
                }

                if ($kind !== null && $kind !== 'define_name') {
                    $rename = $this->symbols->rename($kind, $t->text);
                    $output .= $rename ?? $t->text;
                    continue;
                }

                // Bare T_STRING with no annotation: could be a function call,
                // class reference or constant reference. Inside string
                // interpolation it is always a literal key.
                if ($insideString) {
                    $output .= $t->text;
                    continue;
                }
                $output .= $this->renameBareString($tokens, $i, $t->text);
                continue;
            }

            if ($t->id === T_CONSTANT_ENCAPSED_STRING) {
                $kind = $annotations[$i]['kind'] ?? null;

                if ($kind === 'define_name') {
                    $name = $annotations[$i]['name'];
                    $rename = $this->options->obfuscateConstants
                        ? $this->symbols->rename(SymbolTable::KIND_CONSTANT, $name)
                        : null;
                    $newName = $rename ?? $name;
                    $quote = $t->text[0];
                    $output .= $quote . $newName . $quote;
                    continue;
                }

                if ($kind === 'literal_no_encode') {
                    $output .= $t->text;
                    continue;
                }

                $output .= $this->maybeEncodeStringLiteral($t->text);
                continue;
            }

            $output .= $t->text;
        }

        return $output;
    }

    private function renameMemberAccess(array $tokens, int $i, string $name): string
    {
        $next = $this->nextSignificant($tokens, $i);
        $isCall = $next !== null && $tokens[$next]->id === ord('(');

        $kind = $isCall ? SymbolTable::KIND_METHOD : SymbolTable::KIND_PROPERTY;
        // PHP class constants are accessed via Foo::CONST (no `(`). Only the
        // property/method maps make sense for `->`/`?->`. For `::` we may be
        // accessing a constant or static property; constants live in the
        // constant map.
        $prev = $this->prevSignificant($tokens, $i);
        $isTraitAdaptation = $next !== null
            && ($tokens[$next]->id === T_AS || $tokens[$next]->id === T_INSTEADOF);
        if ($prev !== null && $tokens[$prev]->id === T_DOUBLE_COLON && $isTraitAdaptation) {
            // `use Trait { Trait::method as alias; }` — method name.
            $kind = SymbolTable::KIND_METHOD;
        } elseif ($prev !== null && $tokens[$prev]->id === T_DOUBLE_COLON && !$isCall) {
            // `Foo::BAR` - constant; `Foo::$bar` is a T_VARIABLE which is
            // handled elsewhere.
            $kind = SymbolTable::KIND_CONSTANT;
        }

        $rename = $this->symbols->rename($kind, $name);
        return $rename ?? $name;
    }

    private function renameBareString(array $tokens, int $i, string $name): string
    {
        $next = $this->nextSignificant($tokens, $i);
        $prev = $this->prevSignificant($tokens, $i);
        $isCall = $next !== null && $tokens[$next]->id === ord('(');

        $prevId = $prev !== null ? $tokens[$prev]->id : null;

        // Unresolved named argument label — leave external callables alone.
        if ($next !== null && $tokens[$next]->id === ord(':')
            && ($prevId === ord('(') || $prevId === ord(','))) {
            return $name;
        }
        if ($prev !== null && $this->isTraitAliasName($tokens, $prev)) {
            return $name;
        }

        $isClassContext = in_array($prevId, [
            T_NEW,
            T_EXTENDS,
            T_IMPLEMENTS,
            T_INSTANCEOF,
            T_USE,
            T_INSTEADOF,
        ], true);
        // `Foo::something` - `Foo` here is a class reference.
        if ($next !== null && $tokens[$next]->id === T_DOUBLE_COLON) {
            $isClassContext = true;
        }
        // `new Foo` - even though `Foo` is followed by `(`, it is a class.
        if ($isCall && $prevId === T_NEW) {
            $isClassContext = true;
            $isCall = false;
        }

        if ($isClassContext) {
            $classRename = $this->symbols->rename(SymbolTable::KIND_CLASS, $name);
            if ($classRename !== null) {
                return $classRename;
            }
            return $name;
        }

        if ($isCall) {
            $rename = $this->symbols->rename(SymbolTable::KIND_FUNCTION, $name);
            return $rename ?? $name;
        }

        $classRename = $this->symbols->rename(SymbolTable::KIND_CLASS, $name);
        if ($classRename !== null) {
            return $classRename;
        }

        $constRename = $this->symbols->rename(SymbolTable::KIND_CONSTANT, $name);
        return $constRename ?? $name;
    }

    private function maybeEncodeStringLiteral(string $literal): string
    {
        if (!$this->options->encodeStrings) {
            return $literal;
        }
        if (strlen($literal) < 4) {
            return $literal;
        }
        $quote = $literal[0];
        if ($quote !== '"' && $quote !== "'") {
            return $literal;
        }

        $value = $this->stringLiteralValue($literal);
        if ($value === '' || $value === null) {
            return $literal;
        }

        return "base64_decode('" . base64_encode($value) . "')";
    }

    /**
     * Replace `<?=` tokens inside an eval body with `<?php echo`. The token
     * stream is used so the substring inside string literals is untouched.
     */
    private function normalizeInnerEchoTags(string $code): string
    {
        $output = '';
        $first = true;
        foreach (PhpToken::tokenize("<?php\n" . $code) as $t) {
            if ($first) {
                $first = false;
                continue; // injected open tag
            }
            $output .= $t->id === T_OPEN_TAG_WITH_ECHO ? '<?php echo ' : $t->text;
        }
        return $output;
    }

    /**
     * Re-tokenize the rewritten code and re-emit it with the comment- and
     * whitespace-related options applied.
     */
    private function postProcess(string $code): string
    {
        try {
            $tokens = PhpToken::tokenize($code, TOKEN_PARSE);
        } catch (\ParseError $e) {
            throw new ObfuscationException(
                'Obfuscated code is no longer parseable: ' . $e->getMessage(),
                0,
                $e,
            );
        }
        $output = '';
        $prevSignificant = null;
        $hasPendingWhitespace = false;

        foreach ($tokens as $t) {
            if ($this->options->removeComments && ($t->id === T_COMMENT || $t->id === T_DOC_COMMENT)) {
                $hasPendingWhitespace = true;
                continue;
            }

            if ($t->id === T_WHITESPACE) {
                if ($this->options->removeWhitespace) {
                    $hasPendingWhitespace = true;
                    continue;
                }
                $output .= $t->text;
                continue;
            }

            if ($this->options->removeWhitespace) {
                if ($prevSignificant !== null && $hasPendingWhitespace) {
                    if ($this->needsTokenSeparator($prevSignificant, $t)) {
                        $output .= ' ';
                    }
                }
            } elseif ($hasPendingWhitespace && $prevSignificant !== null) {
                // Comments were stripped: keep a single space so identifiers
                // do not collide.
                if (
                    $this->needsTokenSeparator($prevSignificant, $t)
                    && substr($output, -1) !== ' '
                    && substr($output, -1) !== "\n"
                    && substr($output, -1) !== "\t"
                ) {
                    $output .= ' ';
                }
            }

            $output .= $t->text;

            // A preserved `//` or `#` comment is terminated by a newline.
            // When whitespace is being minified that newline disappears, so
            // re-add one or the following code becomes part of the comment.
            if (
                $this->options->removeWhitespace
                && $t->id === T_COMMENT
                && ($t->text[0] === '#' || str_starts_with($t->text, '//'))
                && !str_ends_with($t->text, "\n")
            ) {
                $output .= "\n";
                $prevSignificant = null;
                $hasPendingWhitespace = false;
                continue;
            }

            $prevSignificant = $t;
            $hasPendingWhitespace = false;
        }

        return $output;
    }

    // ------------------------------------------------------------------
    //  Token helpers
    // ------------------------------------------------------------------

    private function findNextRealBrace(array $tokens, int $from): ?int
    {
        $count = count($tokens);
        for ($i = $from; $i < $count; $i++) {
            $t = $tokens[$i];
            if ($t->id === ord('{')) {
                return $i;
            }
            if ($t->id === ord(';')) {
                return null; // abstract method or interface declaration without body
            }
        }
        return null;
    }

    private function skipTrivia(array $tokens, int $from): int
    {
        $count = count($tokens);
        while ($from < $count) {
            $id = $tokens[$from]->id;
            if ($id !== T_WHITESPACE && $id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                return $from;
            }
            $from++;
        }
        return $count;
    }

    private function prevSignificant(array $tokens, int $from): ?int
    {
        for ($i = $from - 1; $i >= 0; $i--) {
            $id = $tokens[$i]->id;
            if ($id !== T_WHITESPACE && $id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                return $i;
            }
        }
        return null;
    }

    private function nextSignificant(array $tokens, int $from): ?int
    {
        $count = count($tokens);
        for ($i = $from + 1; $i < $count; $i++) {
            $id = $tokens[$i]->id;
            if ($id !== T_WHITESPACE && $id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Does the T_STRING following $prevIdx act as an alias name (optionally
     * behind a visibility modifier) in a trait adaptation block?
     */
    private function isTraitAliasName(array $tokens, int $prevIdx): bool
    {
        while (true) {
            $id = $tokens[$prevIdx]->id;
            if ($id === T_PUBLIC || $id === T_PRIVATE || $id === T_PROTECTED) {
                $prev = $this->prevSignificant($tokens, $prevIdx);
                if ($prev === null) {
                    return false;
                }
                $prevIdx = $prev;
                continue;
            }
            return $id === T_AS;
        }
    }

    /**
     * Is the variable at $i a constructor-promoted property?
     *
     * The token at $i is assumed to be inside a parameter list of a method
     * declared in a class body. A promoted property is preceded by one of
     * `public`, `private`, `protected` or `readonly` somewhere between the
     * previous parameter boundary (`(` or `,`) and the variable itself.
     */
    private function isPromotedProperty(array $tokens, int $i): bool
    {
        $parenDepth = 0;

        for ($j = $i - 1; $j >= 0; $j--) {
            $t = $tokens[$j];

            if ($t->id === T_PUBLIC || $t->id === T_PRIVATE || $t->id === T_PROTECTED || $t->id === T_READONLY) {
                if ($parenDepth === 0) {
                    return true;
                }
                continue;
            }

            if ($t->id === ord('(')) {
                if ($parenDepth > 0) {
                    $parenDepth--;
                    continue;
                }
                return false;
            }
            if ($t->id === ord(')')) {
                $parenDepth++;
                continue;
            }
            if ($t->id === ord(',')) {
                if ($parenDepth === 0) {
                    return false;
                }
            }
        }
        return false;
    }

    /**
     * Decode a single- or double-quoted PHP string literal to its runtime
     * value. Returns null when the literal is not recognised.
     */
    private function stringLiteralValue(string $literal): ?string
    {
        if (strlen($literal) < 2) {
            return null;
        }
        $quote = $literal[0];
        if ($quote !== '"' && $quote !== "'") {
            return null;
        }
        if (substr($literal, -1) !== $quote) {
            return null;
        }
        $inner = substr($literal, 1, -1);

        if ($quote === "'") {
            return strtr($inner, ["\\'" => "'", '\\\\' => '\\']);
        }

        // Decode PHP double-quote escape sequences with correct semantics.
        return $this->decodeDoubleQuoted($inner);
    }

    /**
     * Decode PHP double-quoted string escape sequences, precisely matching
     * runtime semantics.  Built-in `stripcslashes()` diverges on \a, \b, \e,
     * \', \u{xxxx} and any unrecognised escape — all of which PHP keeps literal
     * (except \e and \u which have special PHP-only meaning).
     */
    private function decodeDoubleQuoted(string $s): string
    {
        $result = '';
        $len = strlen($s);
        $i = 0;

        while ($i < $len) {
            $c = $s[$i];
            if ($c !== '\\' || $i + 1 >= $len) {
                $result .= $c;
                $i++;
                continue;
            }
            $ec = $s[++$i];

            switch ($ec) {
                case 'n': $result .= "\n"; $i++; break;
                case 'r': $result .= "\r"; $i++; break;
                case 't': $result .= "\t"; $i++; break;
                case 'v': $result .= "\v"; $i++; break;
                case 'e': $result .= "\e"; $i++; break;
                case 'f': $result .= "\f"; $i++; break;
                case '\\': $result .= '\\'; $i++; break;
                case '$': $result .= '$'; $i++; break;
                case '"': $result .= '"'; $i++; break;
                case 'x':
                    $hex = substr($s, $i + 1, 2);
                    if (preg_match('/^[0-9A-Fa-f]{1,2}$/', $hex)) {
                        $result .= chr((int) hexdec($hex));
                        $i += 1 + strlen($hex);
                    } else {
                        $result .= '\\x';
                        $i++;
                    }
                    break;
                case 'u':
                    if ($i + 1 < $len && $s[$i + 1] === '{') {
                        $close = strpos($s, '}', $i + 2);
                        if ($close !== false) {
                            $hex = substr($s, $i + 2, $close - $i - 2);
                            if ($hex !== '' && preg_match('/^[0-9A-Fa-f]+$/', $hex)) {
                                $cp = (int) hexdec($hex);
                                $result .= mb_chr($cp, 'UTF-8');
                                $i = $close + 1;
                                break;
                            }
                        }
                    }
                    $result .= '\\u';
                    $i++;
                    break;
                default:
                    if ($ec >= '0' && $ec <= '7') {
                        $oct = $ec;
                        for ($j = $i + 1; $j < $len && $j < $i + 3; $j++) {
                            $d = $s[$j];
                            if ($d >= '0' && $d <= '7') {
                                $oct .= $d;
                            } else {
                                break;
                            }
                        }
                        $result .= chr((int) octdec($oct));
                        $i += strlen($oct);
                    } else {
                        $result .= '\\' . $ec;
                        $i++;
                    }
            }
        }
        return $result;
    }

    private function endsWithWordChar(string $s): bool
    {
        if ($s === '') {
            return false;
        }
        $c = $s[strlen($s) - 1];
        return ctype_alnum($c) || $c === '_' || $c === '$';
    }

    /**
     * Would removing the whitespace between two tokens change how PHP lexes
     * the result? Covers identifier gluing, numeric literals absorbing a
     * following `.` and the `--` / `++` operators.
     */
    private function needsTokenSeparator(PhpToken $prev, PhpToken $current): bool
    {
        if ($this->endsWithWordChar($prev->text) && $this->startsWithWordChar($current->text)) {
            return true;
        }

        if (
            ($prev->id === T_LNUMBER || $prev->id === T_DNUMBER)
            && str_starts_with($current->text, '.')
        ) {
            return true;
        }

        if (
            str_ends_with($prev->text, '.')
            && $current->text !== ''
            && ctype_digit($current->text[0])
        ) {
            return true;
        }

        return ($prev->text === '-' && str_starts_with($current->text, '-'))
            || ($prev->text === '+' && str_starts_with($current->text, '+'));
    }

    private function startsWithWordChar(string $s): bool
    {
        if ($s === '') {
            return false;
        }
        $c = $s[0];
        return ctype_alnum($c) || $c === '_' || $c === '$' || $c === '\\';
    }
}
