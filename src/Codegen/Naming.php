<?php

namespace Rosetta\Codegen;

/**
 * Identifier conventions for each target language.
 */
final class Naming
{
    /**
     * Initialisms Go style keeps upper case.
     */
    private const GO_INITIALISMS = [
        'api', 'ascii', 'cpu', 'css', 'dns', 'eof', 'guid', 'html', 'http', 'https', 'id', 'ip', 'json',
        'lhs', 'qps', 'ram', 'rhs', 'rpc', 'sla', 'smtp', 'sql', 'ssh', 'tcp', 'tls', 'ttl', 'udp',
        'ui', 'uid', 'uuid', 'uri', 'url', 'utf8', 'vm', 'xml', 'xmpp', 'xsrf', 'xss',
    ];

    private const RUST_KEYWORDS = [
        'as', 'async', 'await', 'break', 'const', 'continue', 'crate', 'dyn', 'else', 'enum', 'extern',
        'false', 'fn', 'for', 'if', 'impl', 'in', 'let', 'loop', 'match', 'mod', 'move', 'mut', 'pub',
        'ref', 'return', 'static', 'struct', 'super', 'trait', 'true', 'type', 'unsafe', 'use', 'where',
        'while', 'abstract', 'become', 'box', 'do', 'final', 'macro', 'override', 'priv', 'typeof',
        'unsized', 'virtual', 'yield', 'try', 'gen',
    ];

    /**
     * @return list<string>
     */
    public static function words(string $value): array
    {
        $value = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $value);
        $words = preg_split('/[^A-Za-z0-9]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);

        return array_map('strtolower', $words ?: []);
    }

    public static function pascal(string $value): string
    {
        return implode('', array_map('ucfirst', self::words($value)));
    }

    public static function camel(string $value): string
    {
        return lcfirst(self::pascal($value));
    }

    public static function snake(string $value): string
    {
        return implode('_', self::words($value));
    }

    public static function go(string $value): string
    {
        $name = implode('', array_map(
            fn (string $word) => in_array($word, self::GO_INITIALISMS, true) ? strtoupper($word) : ucfirst($word),
            self::words($value),
        ));

        return preg_match('/^[0-9]/', $name) ? 'V'.$name : $name;
    }

    public static function rustField(string $value): string
    {
        $name = self::snake($value);

        return in_array($name, self::RUST_KEYWORDS, true) ? 'r#'.$name : $name;
    }

    /**
     * A Rust enum variant or PHP enum case for an enum value.
     */
    public static function variant(string $value): string
    {
        $name = self::pascal($value);

        return $name === '' || preg_match('/^[0-9]/', $name) ? 'V'.$name : $name;
    }
}
