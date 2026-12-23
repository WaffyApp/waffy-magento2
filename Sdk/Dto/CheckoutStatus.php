<?php

declare(strict_types=1);

namespace Waffy\Ecommerce\Dto;

/** Where a checkout() call stopped. See CheckoutOutcome. */
enum CheckoutStatus: string
{
    /** Done: the payment page can be opened. */
    case Ready = 'ready';

    /** Waffy texted the buyer a code; call checkout() again with it. */
    case OtpRequired = 'otp_required';
}
