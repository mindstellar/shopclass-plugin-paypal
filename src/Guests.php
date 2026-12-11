<?php

/*
 * This file is part of the PayPal Payment plugin for Shopclass.
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\paypal;

use mindstellar\billing\GuestGateway;
use mindstellar\billing\PaymentGateway;

// Cores before Shopclass 7.2 have no guest orders, so there the gateway is a plain one.
if (interface_exists(GuestGateway::class)) {
    /** A gateway that can take a guest's order. */
    interface Guests extends GuestGateway
    {
    }
} else {
    /** A gateway that can take a guest's order. */
    interface Guests extends PaymentGateway
    {
    }
}
