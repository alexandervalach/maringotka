<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Forms\VoucherCampaignFormFactory;
use App\Infrastructure\Database\ConnectionFactory;
use App\Model\GiftVoucherOrderRepository;
use DomainException;
use Nette\Application\UI\Form;

/** Authenticated detail of a single gift voucher order. */
final class VoucherOrderPresenter extends BasePresenter
{
  private readonly GiftVoucherOrderRepository $orders;

  public function __construct(
    ConnectionFactory $connections,
    private readonly VoucherCampaignFormFactory $forms,
  ) {
    parent::__construct();
    $this->orders = new GiftVoucherOrderRepository($connections);
  }

  protected function startup(): void
  {
    parent::startup();
    $this->requireAdmin();
  }

  public function actionDetail(int $id): void
  {
    if ($this->orders->find($id) === null) {
      $this->error('Objednávka neexistuje.', 404);
    }
  }

  public function renderDetail(int $id): void
  {
    $order = $this->orders->find($id);
    if ($order === null) {
      $this->error('Objednávka neexistuje.', 404);
    }

    $document = $order['document'];
    $snapshot = is_string($document) ? json_decode($document, true, 512, JSON_THROW_ON_ERROR) : $document;
    if (!is_array($snapshot)) {
      $this->error('Neplatné údaje objednávky.', 500);
    }

    $this->template->order = $order;
    $this->template->snapshot = $snapshot;
  }

  protected function createComponentConfirmPaymentForm(): Form
  {
    $form = $this->forms->createConfirmVoucherPayment();
    $form->onSuccess[] = function (): void {
      $id = (int) $this->getParameter('id');
      try {
        $this->orders->confirmPayment($id);
      } catch (DomainException $error) {
        $this->flashMessage($error->getMessage(), 'error');
        $this->redirect('this');
      }
      $this->flashMessage('Platba za poukaz bola potvrdená.', 'success');
      $this->redirect('this');
    };
    return $form;
  }
}
