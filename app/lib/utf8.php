<?php
/** Shared by the request bootstrap and the customer portal's ticket writer. */
declare(strict_types=1);

if (!function_exists('utf8_clean')) {
    /**
     * Force valid UTF-8. Wild emails (and mis-encoded clients) send invalid byte
     * sequences; a raw insert would 500 on utf8mb4 with "Incorrect string value".
     *
     * This used to be mb_convert_encoding($s, 'UTF-8', 'UTF-8'). That does yield
     * valid UTF-8, but by replacing every bad byte with '?' — so a pasted em dash
     * was silently saved as a question mark. That failure is worse than the 500
     * it prevents, because nothing reports it: the text is just quietly wrong.
     *
     * Invalid bytes arriving at a UTF-8 form are almost always Windows-1252 out
     * of Word or Outlook — \x97 em dash, \x92 curly apostrophe, \x93/\x94 smart
     * quotes. Decoding as that keeps the character the person actually typed.
     * Windows-1252 defines nearly every byte, so the result is valid UTF-8 even
     * when the input was something else entirely.
     */
    function utf8_clean(string $s): string
    {
        if ($s === '' || mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }

        return mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }
}
