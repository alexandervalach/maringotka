<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Infrastructure\Security\TurnstileVerifier;
use Tester\Assert;

$real = ['success' => true, 'hostname' => 'maringotkanazavadke.sk', 'action' => 'booking_submit'];
Assert::true(TurnstileVerifier::responseIsValid($real, 'booking_submit', ['maringotkanazavadke.sk']));
Assert::false(TurnstileVerifier::responseIsValid($real, 'contact_reveal', ['maringotkanazavadke.sk']));
Assert::false(TurnstileVerifier::responseIsValid($real, 'booking_submit', ['some-other-site.sk']));
Assert::false(TurnstileVerifier::responseIsValid(['success' => false], 'booking_submit', ['maringotkanazavadke.sk']));
Assert::false(TurnstileVerifier::responseIsValid(['success' => true], 'booking_submit', ['maringotkanazavadke.sk']));
Assert::true(TurnstileVerifier::responseIsValid(['success' => true, 'hostname' => 'example.com'], 'booking_submit', [], true));
Assert::false(TurnstileVerifier::responseIsValid(['success' => false, 'hostname' => 'example.com'], 'booking_submit', [], true));
