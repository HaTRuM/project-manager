<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support\Deck;

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Validation\ValidationException;

/**
 * Checks the HTML an agent writes for a slide. A client will open it, so it
 * is content only: nothing that runs, asks for data or loads from outside.
 * Parsing and serialising it back also closes whatever was left open, so a
 * slide can't break the page around it. The response's CSP is the second
 * line of defence (DeckRenderer::headers).
 */
final class DeckHtml
{
    private const FORBIDDEN = [
        'script', 'iframe', 'frame', 'object', 'embed', 'form', 'input', 'button', 'select', 'textarea',
        'meta', 'link', 'base', 'video', 'audio', 'source', 'template', 'noscript', 'foreignobject',
        'animate', 'set', 'animatetransform', 'animatemotion',
    ];

    public static function clean(string $html, int $slide): string
    {
        if (! class_exists(HTMLDocument::class)) {
            self::fail('Las presentaciones necesitan PHP 8.4 o superior en el servidor.');
        }
        $doc = HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', LIBXML_NOERROR, 'UTF-8');

        foreach ($doc->querySelectorAll('*') as $el) {
            /** @var Element $el */
            $tag = strtolower($el->localName);
            if (in_array($tag, self::FORBIDDEN, true)) {
                self::fail("Diapositiva {$slide}: no se admite <{$tag}>. Solo contenido: texto, tablas, imágenes y SVG.");
            }
            foreach (iterator_to_array($el->attributes) as $attr) {
                $name = strtolower($attr->name);
                $value = trim($attr->value);
                if (str_starts_with($name, 'on')) {
                    self::fail("Diapositiva {$slide}: no se admite el atributo {$name}.");
                }
                if (in_array($name, ['src', 'srcset', 'poster', 'background'], true)
                    && preg_match('#^(data:image/(png|jpeg|webp|gif);base64,|\{\{\s*imagen:\d+\s*\}\}$)#i', $value) !== 1) {
                    self::fail("Diapositiva {$slide}: las imágenes de fuera no se cargan. Súbela a la oferta y usa src=\"{{imagen:ID}}\".");
                }
                if (in_array($name, ['href', 'xlink:href'], true) && preg_match('#^(https?://|mailto:|tel:|\#)#i', $value) !== 1) {
                    self::fail("Diapositiva {$slide}: los enlaces deben empezar por https://, mailto: o tel:.");
                }
                if ($name === 'style') {
                    self::css($value, "Diapositiva {$slide}");
                }
            }
            if ($tag === 'style') {
                self::css($el->textContent, "Diapositiva {$slide}");
            }
            if ($tag === 'a') {
                $el->setAttribute('target', '_blank');
                $el->setAttribute('rel', 'noopener noreferrer');
            }
        }

        return trim($doc->body->innerHTML);
    }

    public static function css(string $css, string $where = 'css'): string
    {
        if (str_contains($css, '</') || preg_match('/@import|url\(\s*[\'"]?\s*(?!data:image\/|#)/i', $css) === 1) {
            self::fail("{$where}: el CSS no puede cargar nada de fuera (@import, url(…)). Usa colores, degradados o SVG en línea.");
        }

        return trim($css);
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['slides' => $message]);
    }
}
