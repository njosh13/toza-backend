<?php

declare(strict_types=1);

use App\Support\SvgSanitizer;

function sanitized(string $svg): string
{
    return (new SvgSanitizer)->sanitize($svg);
}

const NS = 'xmlns="http://www.w3.org/2000/svg"';

it('keeps ordinary drawing markup', function () {
    $out = sanitized('<svg '.NS.' viewBox="0 0 10 10"><defs><linearGradient id="g"><stop offset="0" stop-color="#fff"/></linearGradient></defs><g><path d="M0 0L10 10" fill="url(#g)"/><text x="1" y="2">Logo</text></g></svg>');

    expect($out)->toContain('<path d="M0 0L10 10" fill="url(#g)"/>')->toContain('<text')->toContain('viewBox="0 0 10 10"');
});

it('removes scripts, foreignObject, animation and embedded documents with their content', function (string $tag) {
    $out = sanitized('<svg '.NS.'><'.$tag.'><b>bad</b></'.$tag.'><rect width="1" height="1"/></svg>');

    expect($out)->not->toContain($tag)->not->toContain('bad')->toContain('<rect');
})->with(['script', 'foreignObject', 'animate', 'set', 'iframe', 'image', 'a']);

it('removes event handlers on any element', function () {
    $out = sanitized('<svg '.NS.' onload="x()"><rect onclick="x()" ONMOUSEOVER="x()" width="1"/></svg>');

    expect($out)->not->toMatch('/on[a-z]+=/i')->toContain('width="1"');
});

it('allows only same-document references', function () {
    $out = sanitized('<svg '.NS.' xmlns:xlink="http://www.w3.org/1999/xlink"><use href="#a"/><use xlink:href="https://evil.example/x.svg#a"/><use href="javascript:alert(1)"/></svg>');

    expect($out)->toContain('href="#a"')->not->toContain('evil.example')->not->toContain('javascript');
});

it('removes url() values that leave the document, in attributes and style', function () {
    $out = sanitized('<svg '.NS.'><rect fill="url(https://evil.example/p)" style="fill:url(//evil.example/q)" width="1"/><rect style="fill:red" width="2"/></svg>');

    expect($out)->not->toContain('evil.example')->toContain('style="fill:red"');
});

it('drops a stylesheet that imports, scripts or fetches, and keeps a harmless one', function () {
    $bad = sanitized('<svg '.NS.'><style>@import url(https://evil.example/x.css);</style><rect width="1"/></svg>');
    $good = sanitized('<svg '.NS.'><style>.a{fill:#c00}</style><rect class="a" width="1"/></svg>');

    expect($bad)->not->toContain('<style')->not->toContain('evil.example')->and($good)->toContain('.a{fill:#c00}');
});

it('removes comments and processing instructions', function () {
    $out = sanitized('<?xml version="1.0"?><svg '.NS.'><!-- secret --><?php echo 1 ?><rect width="1"/></svg>');

    expect($out)->not->toContain('secret')->not->toContain('<?php');
});

it('refuses a DOCTYPE or entities, however they are spelled', function (string $svg) {
    expect(fn () => sanitized($svg))->toThrow(InvalidArgumentException::class);
})->with([
    'doctype' => ['<!DOCTYPE svg><svg '.NS.'/>'],
    'lowercase' => ['<!doctype svg><svg '.NS.'/>'],
    'entity' => ['<!DOCTYPE svg [<!ENTITY a "b">]><svg '.NS.'>&a;</svg>'],
    'spaced' => ['<! DOCTYPE svg><svg '.NS.'/>'],
]);

it('refuses anything that is not an SVG document', function (string $input) {
    expect(fn () => sanitized($input))->toThrow(InvalidArgumentException::class);
})->with(['not xml' => ['hello'], 'html' => ['<html><body/></html>'], 'broken' => ['<svg '.NS.'><rect></svg>'], 'empty' => ['']]);
