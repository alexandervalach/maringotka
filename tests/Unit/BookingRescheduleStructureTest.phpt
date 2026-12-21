<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Forms\BookingDecisionFormFactory;
use App\Model\BookingManagementRepository;
use Nette\Neon\Neon;
use Tester\Assert;

$form = (new BookingDecisionFormFactory())->createReschedule();
foreach (['expected_arrival', 'expected_departure', 'new_arrival', 'reason', 'move'] as $name) {
  Assert::true(isset($form[$name]));
}
Assert::true($form['new_arrival']->isRequired());
Assert::true($form['reason']->isRequired());
Assert::true(method_exists(BookingManagementRepository::class, 'reschedule'));

$root = dirname(__DIR__, 2);
$migration = (string) file_get_contents($root . '/migrations/202612210001_booking_reschedule.sql');
Assert::contains("v_booking.status <> 'confirmed'", $migration);
Assert::contains('FOR UPDATE', $migration);
Assert::contains('pg_advisory_xact_lock(47810, 1)', $migration);
Assert::contains("AT TIME ZONE 'Europe/Bratislava'", $migration);
Assert::contains("interval '48 hours'", $migration);
Assert::contains('p_new_arrival + v_nights', $migration);
Assert::contains("expires_at < p_new_arrival", $migration);
Assert::contains("v_booking.id, 'rescheduled'", $migration);
Assert::notContains('SET price_quote', $migration);
Assert::notContains('UPDATE booking_payments', $migration);
Assert::notContains('UPDATE payment_attempts', $migration);
Assert::notContains('UPDATE gift_vouchers', $migration);
Assert::notContains('UPDATE booking_invoices', $migration);
Assert::notContains('INSERT INTO booking_mail_outbox', $migration);

$template = (string) file_get_contents($root . '/app/Presenters/templates/BookingManagement/edit.latte');
Assert::contains('{form rescheduleForm}', $template);
Assert::contains("'rescheduled'", $template);
$presenter = (string) file_get_contents($root . '/app/Presenters/BookingManagementPresenter.php');
Assert::contains('$this->requireAdmin()', $presenter);
Assert::contains('$this->bookings->reschedule(', $presenter);

foreach (['sk', 'en'] as $locale) {
  $catalog = Neon::decodeFile($root . '/lang/messages.' . $locale . '.neon');
  Assert::type('array', $catalog);
  Assert::contains('48', (string) $catalog['legal.terms.cancellationText']);
  Assert::contains($locale === 'sk' ? 'telefonickej dohode' : 'telephone agreement', (string) $catalog['legal.terms.cancellationText']);
}
