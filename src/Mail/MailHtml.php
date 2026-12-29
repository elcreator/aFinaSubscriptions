<?php

namespace Elcreator\aFinaSubscriptions\Mail;

/**
 * The HTML of a mail from its plain text: everything is escaped, an empty line starts a paragraph, a line break is a
 * `<br>` and an http(s) address a link. The text may hold what people typed: a reason, a plan title, the site name.
 */
final class MailHtml
{
    /** Addresses end before a space, a quotation mark or an angle bracket. */
    private const URL = '~(https?://[^\s<>"„“”«»]+)~iu';

    public static function of(string $text): string
    {
        // Broken UTF-8 would make the patterns fail and the mail empty.
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));
        $html = [];

        foreach (preg_split('/\n[ \t]*(?:\n[ \t]*)+/', trim($text)) ?: [] as $paragraph) {
            $html[] = '<p>' . str_replace("\n", "<br>\n", self::linked(trim($paragraph))) . '</p>';
        }

        return implode("\n", $html);
    }

    private static function linked(string $text): string
    {
        $html = '';

        foreach (preg_split(self::URL, $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text] as $i => $part) {
            if ($i % 2 === 0) {
                $html .= self::escaped($part);

                continue;
            }

            // The punctuation of the sentence is not part of the address, nor is a bracket that was opened before it.
            $url = rtrim($part, '.,;:!?\'');

            if (str_ends_with($url, ')') && !str_contains($url, '(')) {
                $url = rtrim($url, '.,;:!?\')');
            }

            $html .= '<a href="' . self::escaped($url) . '">' . self::escaped($url) . '</a>' . self::escaped(substr($part, strlen($url)));
        }

        return $html;
    }

    private static function escaped(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
