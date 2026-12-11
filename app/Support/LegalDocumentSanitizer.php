<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Server-side HTML sanitisation for legal document content — the admin
 * Legal & Compliance editor now offers a visual rich-text mode and a raw
 * HTML source mode (see legal-documents.blade.php's editor), and either
 * one can submit arbitrary HTML. This is what actually stands between
 * that and a stored/served <script>, an onclick/onerror attribute, or a
 * javascript: URL — never the browser-side editor alone, which only
 * shapes what an admin is *encouraged* to paste, not what the server
 * accepts.
 *
 * Deliberately narrow: only the tags/attributes a real legal document
 * (headings, paragraphs, lists, basic tables, links) and Quill's own
 * output actually need. {{token}} placeholders are plain text content as
 * far as HTML is concerned, so they pass through untouched — sanitising
 * here never interferes with LegalDocument::renderedContent()'s later
 * token interpolation.
 */
class LegalDocumentSanitizer
{
    public static function clean(string $html): string
    {
        $config = HTMLPurifier_Config::createDefault();
        $cacheDir = storage_path('framework/cache/htmlpurifier');
        if (! is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        $config->set('Cache.SerializerPath', $cacheDir);
        $config->set('HTML.Allowed', implode(',', [
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'p', 'br', 'hr',
            'strong', 'b', 'em', 'i', 'u', 's',
            'ul', 'ol', 'li',
            'blockquote',
            'a[href|title]',
            'table', 'thead', 'tbody', 'tr', 'td', 'th',
            'span', 'div',
        ]));
        // http(s)/mailto only — never javascript:, data:, or any other
        // scheme a pasted link could carry.
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
        $config->set('HTML.TargetBlank', false);
        $config->set('Attr.AllowedFrameTargets', []);
        // No inline style/class retained — nothing a legal document needs
        // depends on either, and it closes off CSS-based attack vectors
        // (expression(), url() exfiltration, etc.) for free.
        $config->set('CSS.AllowedProperties', []);

        return (new HTMLPurifier($config))->purify($html);
    }
}
