<?php

use Yogi\ParallelQuery\PlaceholderConverter;

it('converts ordinary placeholders to numbered ones', function () {
    expect(PlaceholderConverter::convert('select * from users where id = ? and age > ?'))
        ->toBe('select * from users where id = $1 and age > $2');
});

it('leaves a ? that lives inside a string literal alone', function () {
    $sql = "select * from t where name = 'a ? b' and id = ?";

    expect(PlaceholderConverter::convert($sql))
        ->toBe("select * from t where name = 'a ? b' and id = \$1");
});

it('treats a doubled single quote as an escaped quote, not the end of the literal', function () {
    // The literal is: it's a ? mark  -> the inner ? must stay literal,
    // and only the trailing ? becomes $1.
    $sql = "select ? , 'it''s a ? mark' , ?";

    expect(PlaceholderConverter::convert($sql))
        ->toBe("select \$1 , 'it''s a ? mark' , \$2");
});

it('leaves SQL without placeholders untouched', function () {
    $sql = 'select 1 as n';

    expect(PlaceholderConverter::convert($sql))->toBe($sql);
});

it('ignores a ? inside a double-quoted identifier', function () {
    $sql = 'select "weird?col" from t where id = ?';

    expect(PlaceholderConverter::convert($sql))
        ->toBe('select "weird?col" from t where id = $1');
});

it('numbers placeholders left to right across many', function () {
    $sql = 'insert_marker ? ? ? ? ?';

    expect(PlaceholderConverter::convert($sql))
        ->toBe('insert_marker $1 $2 $3 $4 $5');
});
