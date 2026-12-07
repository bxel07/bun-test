<?php

namespace Yogi\ParallelQuery;

/**
 * Converts Laravel/PDO positional placeholders (`?`) into PostgreSQL's native
 * numbered placeholders (`$1, $2, ...`).
 *
 * The conversion is literal-aware: a `?` that appears inside a string literal is
 * left untouched, and doubled quotes (`''` or `""`) are treated as an escaped
 * quote *inside* the literal, not as the end of it.
 *
 * Scope note: PostgreSQL also uses `?`, `?|` and `?&` as JSON operators. Laravel's
 * query grammar does not emit those as bare `?`, so for this prototype every
 * unquoted `?` is treated as a bind placeholder. That boundary moves to the Rust
 * engine later, where SQLx owns placeholder handling.
 */
final class PlaceholderConverter
{
    public static function convert(string $sql): string
    {
        $out = '';
        $length = strlen($sql);
        $position = 0;
        $placeholder = 0;
        $quote = null; // the active quote char ("'" or '"'), or null when outside a literal

        while ($position < $length) {
            $char = $sql[$position];

            if ($quote !== null) {
                $out .= $char;

                if ($char === $quote) {
                    // A doubled quote is an escaped quote: consume both, stay inside.
                    if ($position + 1 < $length && $sql[$position + 1] === $quote) {
                        $out .= $sql[$position + 1];
                        $position += 2;

                        continue;
                    }

                    // Otherwise the literal ends here.
                    $quote = null;
                }

                $position++;

                continue;
            }

            if ($char === "'" || $char === '"') {
                $quote = $char;
                $out .= $char;
                $position++;

                continue;
            }

            if ($char === '?') {
                $placeholder++;
                $out .= '$' . $placeholder;
                $position++;

                continue;
            }

            $out .= $char;
            $position++;
        }

        return $out;
    }
}
