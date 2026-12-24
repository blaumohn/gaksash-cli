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
 * - Vorlagen-Code (tests/vorlage/ außerhalb von tests/vorlage/tests/)
 *   und alles übrige außerhalb der CLI: nur Klassen ohne @internal.
 * - CLI (src/cli, src/Testing, bin, scripts) und Tests der Vorlage
 *   (Ordner tests/vorlage/tests/): zusätzlich Klassen, deren Vermerk
 *   „Nur für die CLI“ sagt (Bauwerkzeuge).
 * - Testcode der CLI (tests/php, tests/consumer): frei.
 *
 * Ausnahme dateiweise: Ein Vermerk im Kommentar einer Testdatei der
 * Vorlage (grenze-pruefen: erlaubt A, B (Grund)) erlaubt interne
 * Klassen; er gilt nur dort.
 *
 * Eine unbekannte Klasse (keine Datei in vendor) ist ein Verstoß.
 * Meldung je Verstoß: Datei:Zeile, Klasse, Grund; Exit 1.
 *
 * Lage vorlage (--lage=vorlage, für Vorlage-Repos): geprüft werden
 * vorlage/, tests/ und scripts/. vorlage/ und scripts/ nennen nur
 * Klassen ohne @internal; tests/ (Tests der Vorlage) dürfen zusätzlich
 * Bauwerkzeuge nennen, und der Vermerk gilt dort.
 *
 * Aufruf: php scripts/grenze-pruefen.php [--wurzel=ORDNER]
 *         [--lage=cli|vorlage] [--laufzeit=ORDNER]
 * --laufzeit: Ordner der Laufzeit (Paketwurzel mit src/Http/); Vorgabe
 * <wurzel>/vendor/blaumohn/gaksash-runtime. Ungültige Argumente,
 * unbekannte Lage oder fehlender Laufzeitordner: Exit 2.
 */

const NAMESPACE_PREFIX = 'Gaksash\\Runtime\\';
const RUNTIME_PACKAGE = 'vendor/blaumohn/gaksash-runtime';
const RUNTIME_HTTP = '/src/Http/';
const CLI_MARK = 'Nur für die CLI';
const SKIPPED_FOLDERS = ['node_modules', 'vendor', 'var', '.git'];

// Je Lage: scan = geprüfte Ordner; tools = Ordner, die die Bauwerkzeuge
// nennen dürfen; tests = Tests der Vorlage (wie die CLI, der Vermerk
// wirkt); free = Testcode ohne Prüfung.
const PLACES = [
    'cli' => [
        'scan' => ['src', 'tests', 'bin', 'scripts', 'public'],
        'tools' => ['src/cli/', 'src/Testing/', 'bin/', 'scripts/'],
        'tests' => '#^tests/vorlage/tests/#',
        'free' => ['tests/php/', 'tests/consumer/'],
    ],
    'vorlage' => [
        'scan' => ['vorlage', 'tests', 'scripts'],
        'tools' => [],
        'tests' => '#^tests/#',
        'free' => [],
    ],
];

// Vermerk in einer Testdatei einer Vorlage (Kommentar), z. B.
// „grenze-pruefen: erlaubt AppContext, ErrorHandler (app-844.5.58)“:
// Die Datei darf die genannten Klassen auch dann nennen, wenn sie
// @internal sind (der Grund steht in Klammern). Eine unbekannte Klasse
// bleibt ein Verstoß.
const ALLOW_MARK =
    '#grenze-pruefen:\s*erlaubt\s+([^()]+?)\s*\(([^)]+)\)#u';

/**
 * Einstellungen aus den Argumenten oder eine Fehlermeldung (Exit 2).
 *
 * @return array{root: string, place: array, source: string}|string
 */
function settings(array $argv): array|string
{
    $options = ['wurzel' => dirname(__DIR__), 'lage' => 'cli'];
    foreach (array_slice($argv, 1) as $argument) {
        $known = preg_match(
            '/^--(wurzel|lage|laufzeit)=(.*)$/s',
            $argument,
            $m
        );
        if ($known !== 1) {
            return 'ungültiges Argument ' . $argument;
        }
        $options[$m[1]] = $m[1] === 'lage' ? $m[2] : rtrim($m[2], '/');
    }
    if (!isset(PLACES[$options['lage']])) {
        return 'unbekannte Lage „' . $options['lage'] . '“ (erlaubt: '
            . implode(', ', array_keys(PLACES)) . ')';
    }
    if (!is_dir($options['wurzel'])) {
        return 'ungültiger Ordner ' . $options['wurzel'];
    }
    $explicit = isset($options['laufzeit']);
    $runtime = $options['laufzeit']
        ?? $options['wurzel'] . '/' . RUNTIME_PACKAGE;
    if (($explicit || $options['lage'] === 'vorlage')
        && !is_dir($runtime)) {
        return 'Laufzeitordner fehlt: ' . $runtime;
    }
    return [
        'root' => $options['wurzel'],
        'place' => PLACES[$options['lage']],
        'source' => $runtime . RUNTIME_HTTP,
    ];
}

/**
 * @return list<string> Pfade relativ zur Wurzel, aufsteigend.
 */
function phpFiles(string $root, array $place): array
{
    $found = [];
    foreach ($place['scan'] as $folder) {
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
function classDocblock(string $source, string $class): ?string
{
    $relative = substr($class, strlen(NAMESPACE_PREFIX));
    $file = $source . str_replace('\\', '/', $relative) . '.php';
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
    array $settings,
    string $file,
    string $class,
    array $allowed
): ?string {
    $source = $settings['source'];
    $place = $settings['place'];
    $docblock = classDocblock($source, $class);
    if ($docblock === null) {
        return isNamespace($source, $class)
            ? null
            : 'unbekannte Klasse (keine Datei unter ' . $source . ')';
    }
    if (in_array($class, $allowed, true)) {
        return null;
    }
    if (startsWithAny($file, $place['free'])) {
        return null;
    }
    if (!str_contains($docblock, '@internal')) {
        return null;
    }
    if (str_contains($docblock, CLI_MARK)) {
        return mayUseBuildTools($place, $file)
            ? null
            : 'Bauwerkzeug der CLI (@internal, ' . CLI_MARK
                . '), hier nicht erlaubt';
    }
    return 'interne Klasse (@internal) der Laufzeit';
}

function mayUseBuildTools(array $place, string $file): bool
{
    return startsWithAny($file, $place['tools'])
        || preg_match($place['tests'], $file) === 1;
}

/**
 * Ein Namensraum der Laufzeit (Ordner), den ein use importiert; seine
 * Klassen prüft die Nennung mit dem Alias.
 */
function isNamespace(string $source, string $name): bool
{
    $relative = substr($name . '\\', strlen(NAMESPACE_PREFIX));
    return is_dir($source . str_replace('\\', '/', $relative));
}

/**
 * Klassen aus dem Vermerk „grenze-pruefen: erlaubt A, B (Grund)“ in
 * einem Kommentar der Datei; gilt nur für Tests einer Vorlage.
 *
 * @return list<string> volle Klassennamen
 */
function allowedClasses(array $place, string $file, string $code): array
{
    if (preg_match($place['tests'], $file) !== 1) {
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
function findViolations(array $settings): array
{
    $root = $settings['root'];
    $messages = [];
    foreach (phpFiles($root, $settings['place']) as $file) {
        $code = (string) file_get_contents($root . '/' . $file);
        $allowed = allowedClasses($settings['place'], $file, $code);
        foreach (mentions($code) as [$class, $line]) {
            $reason = violation($settings, $file, $class, $allowed);
            if ($reason !== null) {
                $messages[] = "$file:$line: $class: $reason";
            }
        }
    }
    return $messages;
}

function main(array $argv): int
{
    $settings = settings($argv);
    if (is_string($settings)) {
        fwrite(
            STDERR,
            'lint:grenze: ' . $settings . "\n"
            . "(Aufruf: [--wurzel=ORDNER] [--lage=cli|vorlage] "
            . "[--laufzeit=ORDNER])\n"
        );
        return 2;
    }
    $messages = findViolations($settings);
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
