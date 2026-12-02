<?php

declare(strict_types=1);

use App\Helpers\PaymentEmailTemplate;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$markdown = <<<'MARKDOWN'
| Položka | Výpočet | Cena |
| :--- | ---: | ---: |
| Wellness | 3 × 20,00 € | 60,00 € |
| **Spolu** | | **60,00 €** |
MARKDOWN;

$html = PaymentEmailTemplate::renderMarkdown($markdown);
Assert::contains('<table', $html);
Assert::contains('<th scope="col"', $html);
Assert::contains('<strong>Spolu</strong>', $html);
Assert::contains('<strong>60,00 €</strong>', $html);
Assert::contains('border-collapse:collapse', $html);

$plain = PaymentEmailTemplate::plainText($markdown);
Assert::contains('Wellness: 3 × 20,00 € = 60,00 €', $plain);
Assert::contains('Spolu: 60,00 €', $plain);
Assert::notContains('| ---:', $plain);

$english = <<<'MARKDOWN'
| Item | Amount |
| :--- | ---: |
| Gift voucher | **175.00 EUR** |
MARKDOWN;
Assert::contains('Gift voucher: 175.00 EUR', PaymentEmailTemplate::plainText($english));
Assert::contains('<table', PaymentEmailTemplate::renderMarkdown($english));

$unsafe = <<<'MARKDOWN'
| Item | Price |
| :--- | ---: |
| <img src=x onerror=alert(1)> | **250,00 €** |
MARKDOWN;
Assert::notContains('<img', PaymentEmailTemplate::renderMarkdown($unsafe));
Assert::contains('&lt;img', PaymentEmailTemplate::renderMarkdown($unsafe));
Assert::notContains('<table', PaymentEmailTemplate::renderMarkdown('| incomplete | table |'));
Assert::contains('<strong>Príjemca:</strong>', PaymentEmailTemplate::renderMarkdown('**Príjemca:** Osoba'));
