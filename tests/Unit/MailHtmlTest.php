<?php

use Elcreator\aFinaSubscriptions\Mail\MailHtml;

it('makes HTML of a plain text', function (string $text, string $html) {
    expect(MailHtml::of($text))->toBe($html);
})->with([
    'paragraphs and breaks' => ["Hello,\n\none\ntwo\r\n \r\n\r\nthree\n", "<p>Hello,</p>\n<p>one<br>\ntwo</p>\n<p>three</p>"],
    'markup' => ['Tom & "Jo" <b>x</b> <script>', '<p>Tom &amp; &quot;Jo&quot; &lt;b&gt;x&lt;/b&gt; &lt;script&gt;</p>'],
    'an address with a query' => ['Pay: https://a.test/p?x=1&y=2.', '<p>Pay: <a href="https://a.test/p?x=1&amp;y=2">https://a.test/p?x=1&amp;y=2</a>.</p>'],
    'an address in brackets' => ['(see http://a.test/p).', '<p>(see <a href="http://a.test/p">http://a.test/p</a>).</p>'],
    'an address with brackets' => ['http://a.test/p_(b)', '<p><a href="http://a.test/p_(b)">http://a.test/p_(b)</a></p>'],
    'an address cannot leave its attribute' => ['https://a.test/"onclick="x\'y', '<p><a href="https://a.test/">https://a.test/</a>&quot;onclick=&quot;x&#039;y</p>'],
    'letters of any script' => ['„https://a.test/účet“', '<p>„<a href="https://a.test/účet">https://a.test/účet</a>“</p>'],
    'no link of another scheme' => ['javascript:alert(1)', '<p>javascript:alert(1)</p>'],
    'broken UTF-8' => ["a\xC3 b", '<p>a? b</p>'],
]);
