<?php

namespace App\Support;

/**
 * Sanitiser for the 'plain' editor_type templates (see
 * CommunicationTemplateCatalog) — SMS and in-app content, and the email
 * body for every template that is delivered as plain text today via
 * App\Mail\GenericNotificationMail. Strips any HTML entirely rather than
 * allowing a safe subset (LegalDocumentSanitizer's approach): these
 * channels have never rendered HTML, so markup pasted into the editor is
 * noise to remove, not content to preserve.
 */
class CommunicationPlainTextSanitizer
{
    public static function clean(string $content): string
    {
        // decode first so an entity-encoded tag (e.g. "&lt;script&gt;")
        // doesn't survive strip_tags() as literal text that still LOOKS
        // like markup; then strip any real tags; then collapse the common
        // case of a rich editor's own <br>/<p> structure (which something
        // pasted from elsewhere could carry in) into plain newlines before
        // the final strip, so content doesn't lose its line breaks.
        $withLineBreaks = preg_replace('/<\s*(br|\/p|\/div)\s*\/?>/i', "\n", $content);

        $stripped = strip_tags(html_entity_decode($withLineBreaks, ENT_QUOTES | ENT_HTML5));

        // Collapse 3+ blank lines down to at most one, and trim trailing
        // whitespace per line — purely cosmetic, never changes meaning.
        $normalized = preg_replace("/[ \t]+\n/", "\n", $stripped);
        $normalized = preg_replace("/\n{3,}/", "\n\n", $normalized);

        return trim($normalized);
    }
}
