<?php

namespace App\Services\Payments;

use RuntimeException;

/** Провайдер не смог начать оплату (сеть, 4xx/5xx). Заказ при этом сохранён — оплату можно повторить. */
class PaymentException extends RuntimeException {}
