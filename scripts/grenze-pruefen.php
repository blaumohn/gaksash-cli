<?php

declare(strict_types=1);

/**
 * Prüft die Grenze öffentlich/intern der Laufzeit (lint:grenze).
 *
 * Findet in PHP-Dateien jede Nennung einer Klasse Gaksash\Runtime\…
 * (use-Anweisungen und voll qualifizierte Namen), sucht die Klasse
 * unter vendor/blaumohn/gaksash-runtime/src/Http/ und liest ihren
 * Klassen-Docblock:
 *
 * - Vorlagen-Code (vorlagen/ außerhalb von tests/, tests/vorlage/)
 *   und alles übrige außerhalb der CLI: nur Klassen ohne @internal.
 * - CLI (src/cli, src/Testing, bin, scripts) und Tests der Vorlagen
 *   (Ordner tests/ je Vorlage): zusätzlich Klassen, deren Vermerk
 *   „Nur für die CLI“ sagt (Bauwerkzeuge).
 * - Testcode der CLI (tests/php, tests/consumer): frei.
 *
 * Ausnahme dateiweise: Ein Vermerk im Kommentar einer Testdatei einer
 * Vorlage (grenze-pruefen: erlaubt A, B (Grund)) erlaubt interne
 * Klassen; er gilt nur dort.
 *
 * Eine unbekannte Klasse (keine Datei in vendor) ist ein Verstoß.
 * Meldung je Verstoß: Datei:Zeile, Klasse, Grund; Exit 1.
 *
 * Aufruf: php scripts/grenze-pruefen.php [--wurzel=ORDNER]
 */

const NAMESPACE_PREFIX = 'Gaksash\\Runtime\\';
const RUNTIME_SOURCE = 'vendor/blaumohn/gaksash-runtime/src/Http/';
const CLI_MARK = 'Nur für die CLI';

const SCAN_FOLDERS = [
    'src', 'tests', 'bin', 'scripts', 'public', 'vorlagen',
];
const SKIPPED_FOLDERS = ['node_modules', 'vendor', 'var', '.git'];

// Ordner, die die Bauwerkzeuge nennen dürfen.
const CLI_FOLDERS = ['src/cli/', 'src/Testing/', 'bin/', 'scripts/'];
// Tests der Vorlagen: wie die CLI.
const TEMPLATE_TESTS = '#^vorlagen/[^/]+/tests/#';
// Testcode der CLI: keine Prüfung.
const FREE_FOLDERS = ['tests/php/', 'tests/consumer/'];

// Vermerk in einer Testdatei einer Vorlage (Kommentar), z. B.
// „grenze-pruefen: erlaubt AppContext, ErrorHandler (app-844.5.58)“:
// Die Datei darf die genannten Klassen auch dann nennen, wenn sie
// @internal sind (der Grund steht in Klammern). Eine unbekannte Klasse
// bleibt ein Verstoß.
const ALLOW_MARK =
    '#grenze-pruefen:\s*erlaubt\s+([^()]+?)\s*\(([^)]+)\)#u';

/**
 * Wurzel aus --wurzel=ORDNER (Vorgabe: Elternordner des Skripts);
 * null, wenn das Argument oder der Ordner ungültig ist.
 */
function rootFolder(array $argv): ?string
{
    $root = dirname(__DIR__);
    foreach (array_slice($argv, 1) as $argument) {
        if (!str_starts_with($argument, '--wurzel=')) {
            return null;
        }
        $root = rtrim(substr($argument, strlen('--wurzel=')), '/');
    }
    return is_dir($root) ? $root : null;
}

/**
 * @return list<string> Pfade relativ zur Wurzel, aufsteigend.
 */
function phpFiles(string $root): array
{
    $found = [];
    foreach (SCAN_FOLDERS as $folder) {
        foreach (filesBelow($root, $folder) as $path) {
            $found[] = $path;
        }
    }
    sort($found);
    return $found;
}

/**
 * @return list<string>
 */
function filesBelow(string $root, string $folder): array
{
    if (!is_dir($root . '/' . $folder)) {
        return [];
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator(
                $root . '/' . $folder,
                FilesystemIterator::SKIP_DOTS
            ),
            static fn ($file) => !in_array(
                $file->getFilename(),
                SKIPPED_FOLDERS,
                true
            )
        )
    );
    $found = [];
    foreach ($iterator as $file) {
        if (isPhpFile($file->getPathname(), $folder)) {
            $found[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    return $found;
}

function isPhpFile(string $path, string $folder): bool
{
    if (str_ends_with($path, '.php')) {
        return true;
    }
    // bin/ führt Einstiege ohne Endung mit PHP-Shebang.
    $extension = pathinfo($path, PATHINFO_EXTENSION);
    if ($folder !== 'bin' || $extension !== '') {
        return false;
    }
    $first = fgets(fopen($path, 'r')) ?: '';
    return str_starts_with($first, '#!') && str_contains($first, 'php');
}

/**
 * @return list<array{0: string, 1: int}> Klassenname, Zeile
 */
function mentions(string $code): array
{
    $found = [];
    $aliases = [];
    $tokens = token_get_all($code);
    foreach ($tokens as $index => $token) {
        if (!is_array($token) || !isName($token)) {
            continue;
        }
        $aliases += importAlias($tokens, $index);
        foreach (namesOf($tokens, $index, $aliases) as $name) {
            $found[] = [$name, $token[2]];
        }
    }
    return $found;
}

function isName(array $token): bool
{
    return in_array(
        $token[0],
        [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED],
        true
    );
}

/**
 * Klassennamen der Laufzeit, die das Token nennt (Gruppen-use: mehrere;
 * über einen Namensraum-Import ergänzte Namen: aufgelöst).
 *
 * @param array<string, string> $aliases Alias => Name aus use
 * @return list<string>
 */
function namesOf(array $tokens, int $index, array $aliases): array
{
    $name = ltrim($tokens[$index][1], '\\');
    if ($name === rtrim(NAMESPACE_PREFIX, '\\')) {
        return groupNames($tokens, $index);
    }
    if (str_starts_with($name, NAMESPACE_PREFIX)) {
        return [$name];
    }
    [$first, $rest] = array_pad(explode('\\', $name, 2), 2, null);
    $isRelative = $tokens[$index][0] === T_NAME_QUALIFIED
        && $rest !== null && isset($aliases[$first]);
    return $isRelative ? [$aliases[$first] . '\\' . $rest] : [];
}

/**
 * Alias aus `use Gaksash\Runtime[\Teil] [as Alias];` (Import eines
 * Namens der Laufzeit, kein Gruppen-use).
 *
 * @return array<string, string> Alias => voller Name
 */
function importAlias(array $tokens, int $index): array
{
    $name = ltrim($tokens[$index][1], '\\');
    $isRuntime = $name === rtrim(NAMESPACE_PREFIX, '\\')
        || str_starts_with($name, NAMESPACE_PREFIX);
    $next = tokenAt($tokens, $index, 1);
    $isImport = $next !== T_NS_SEPARATOR
        && isImportItem($tokens, $index);
    if (!$isRuntime || !$isImport) {
        return [];
    }
    $parts = explode('\\', $name);
    $alias = end($parts);
    $aliasIndex = significantIndex($tokens, $index, 2);
    if ($next === T_AS && $aliasIndex !== null) {
        $alias = $tokens[$aliasIndex][1];
    }
    return [$alias => $name];
}

/**
 * Steht das Token in einer use-Liste (use A, B as C, Gaksash\Runtime;)?
 */
function isImportItem(array $tokens, int $index): bool
{
    $listed = [',', T_AS, T_STRING, T_NAME_QUALIFIED];
    $i = $index;
    while (($i = significantIndex($tokens, $i, -1)) !== null) {
        $kind = is_array($tokens[$i]) ? $tokens[$i][0] : $tokens[$i];
        if ($kind === T_USE) {
            return true;
        }
        if (!in_array($kind, $listed, true)) {
            return false;
        }
    }
    return false;
}

/**
 * Index des $count-ten Tokens ohne Leerraum und Kommentare vor
 * ($count negativ) oder nach $index; null, wenn es keins gibt.
 */
function significantIndex(array $tokens, int $index, int $count): ?int
{
    $step = $count < 0 ? -1 : 1;
    for ($i = $index + $step; isset($tokens[$i]); $i += $step) {
        $token = $tokens[$i];
        $skipped = is_array($token)
            && in_array($token[0], [T_WHITESPACE, T_COMMENT], true);
        $count -= $skipped ? 0 : $step;
        if ($count === 0) {
            return $i;
        }
    }
    return null;
}

/**
 * Art des Nachbartokens ($step = -1 oder 1); Zeichen als String.
 */
function tokenAt(array $tokens, int $index, int $step): int|string|null
{
    $found = significantIndex($tokens, $index, $step);
    if ($found === null) {
        return null;
    }
    $token = $tokens[$found];
    return is_array($token) ? $token[0] : $token;
}

/**
 * use Gaksash\Runtime\{A, B\C, D as E};
 *
 * @return list<string>
 */
function groupNames(array $tokens, int $index): array
{
    $separator = $tokens[$index + 1] ?? null;
    $open = $tokens[$index + 2] ?? null;
    if (!is_array($separator) || $separator[0] !== T_NS_SEPARATOR
        || $open !== '{') {
        return [];
    }
    $names = [];
    $current = '';
    $aliased = false;
    for ($i = $index + 3; $i < count($tokens); $i++) {
        $part = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
        if ($part === ',' || $part === '}') {
            $names[] = $current;
            $current = '';
            $aliased = false;
        } elseif (is_array($tokens[$i]) && $tokens[$i][0] === T_AS) {
            $aliased = true;
        } elseif (!$aliased) {
            $current .= trim($part);
        }
        if ($part === '}') {
            break;
        }
    }
    return array_map(
        static fn ($name) => NAMESPACE_PREFIX . $name,
        array_values(array_filter($names, static fn ($n) => $n !== ''))
    );
}

/**
 * Klassen-Docblock der Laufzeitklasse; null, wenn die Datei fehlt.
 */
function classDocblock(string $root, string $class): ?string
{
    $relative = substr($class, strlen(NAMESPACE_PREFIX));
    $file = $root . '/' . RUNTIME_SOURCE
        . str_replace('\\', '/', $relative) . '.php';
    if (!is_file($file)) {
        return null;
    }
    $doc = '';
    $tokens = token_get_all((string) file_get_contents($file));
    foreach ($tokens as $index => $token) {
        if (!is_array($token)) {
            $doc = in_array($token, [';', '{'], true) ? '' : $doc;
            continue;
        }
        if ($token[0] === T_DOC_COMMENT) {
            $doc = $token[1];
        }
        if (isDeclaration($tokens, $index)) {
            return $doc;
        }
    }
    return $doc;
}

function isDeclaration(array $tokens, int $index): bool
{
    $kinds = [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM];
    if (!in_array($tokens[$index][0], $kinds, true)) {
        return false;
    }
    $before = $index - 1;
    while ($before >= 0 && is_array($tokens[$before])
        && $tokens[$before][0] === T_WHITESPACE) {
        $before--;
    }
    return !(is_array($tokens[$before])
        && $tokens[$before][0] === T_DOUBLE_COLON);
}

/**
 * Grund des Verstoßes oder null.
 *
 * @param list<string> $allowed Klassen aus dem Vermerk der Datei
 */
function violation(
    string $root,
    string $file,
    string $class,
    array $allowed
): ?string {
    $docblock = classDocblock($root, $class);
    if ($docblock === null) {
        return isNamespace($root, $class)
            ? null
            : 'unbekannte Klasse (keine Datei unter '
                . RUNTIME_SOURCE . ')';
    }
    if (in_array($class, $allowed, true)) {
        return null;
    }
    if (startsWithAny($file, FREE_FOLDERS)) {
        return null;
    }
    if (!str_contains($docblock, '@internal')) {
        return null;
    }
    if (str_contains($docblock, CLI_MARK)) {
        return mayUseBuildTools($file)
            ? null
            : 'Bauwerkzeug der CLI (@internal, ' . CLI_MARK
                . '), hier nicht erlaubt';
    }
    return 'interne Klasse (@internal) der Laufzeit';
}

function mayUseBuildTools(string $file): bool
{
    return startsWithAny($file, CLI_FOLDERS)
        || preg_match(TEMPLATE_TESTS, $file) === 1;
}

/**
 * Ein Namensraum der Laufzeit (Ordner), den ein use importiert; seine
 * Klassen prüft die Nennung mit dem Alias.
 */
function isNamespace(string $root, string $name): bool
{
    $relative = substr($name . '\\', strlen(NAMESPACE_PREFIX));
    return is_dir(
        $root . '/' . RUNTIME_SOURCE . str_replace('\\', '/', $relative)
    );
}

/**
 * Klassen aus dem Vermerk „grenze-pruefen: erlaubt A, B (Grund)“ in
 * einem Kommentar der Datei; gilt nur für Tests einer Vorlage.
 *
 * @return list<string> volle Klassennamen
 */
function allowedClasses(string $file, string $code): array
{
    if (preg_match(TEMPLATE_TESTS, $file) !== 1) {
        return [];
    }
    $allowed = [];
    foreach (token_get_all($code) as $token) {
        if (!is_array($token) || $token[0] !== T_COMMENT
            && $token[0] !== T_DOC_COMMENT) {
            continue;
        }
        if (preg_match(ALLOW_MARK, $token[1], $found) !== 1) {
            continue;
        }
        foreach (explode(',', $found[1]) as $name) {
            $allowed[] = NAMESPACE_PREFIX . trim($name);
        }
    }
    return $allowed;
}

/**
 * @param list<string> $folders
 */
function startsWithAny(string $file, array $folders): bool
{
    foreach ($folders as $folder) {
        if (str_starts_with($file, $folder)) {
            return true;
        }
    }
    return false;
}

/**
 * @return list<string> Meldungen
 */
function findViolations(string $root): array
{
    $messages = [];
    foreach (phpFiles($root) as $file) {
        $code = (string) file_get_contents($root . '/' . $file);
        $allowed = allowedClasses($file, $code);
        foreach (mentions($code) as [$class, $line]) {
            $reason = violation($root, $file, $class, $allowed);
            if ($reason !== null) {
                $messages[] = "$file:$line: $class: $reason";
            }
        }
    }
    return $messages;
}

function main(array $argv): int
{
    $root = rootFolder($argv);
    if ($root === null) {
        fwrite(
            STDERR,
            "lint:grenze: ungültiges Argument oder Ordner "
            . "(erwartet: [--wurzel=ORDNER] mit vorhandenem Ordner)\n"
        );
        return 2;
    }
    $messages = findViolations($root);
    foreach ($messages as $message) {
        fwrite(STDERR, $message . "\n");
    }
    if ($messages !== []) {
        fwrite(
            STDERR,
            'lint:grenze: ' . count($messages)
                . " Verstoß/Verstöße\n"
        );
        return 1;
    }
    echo "lint:grenze: ok\n";
    return 0;
}

exit(main($argv));
