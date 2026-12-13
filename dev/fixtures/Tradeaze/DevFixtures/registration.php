<?php
/**
 * Copyright © Tradeaze Ltd. All rights reserved.
 * See COPYING.txt for license details.
 *
 * DEV-ONLY MODULE. Mounted into app/code by dev/docker-compose.yml only, and
 * export-ignored from composer dist archives. It must never ship to
 * merchants.
 */
declare(strict_types=1);

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(
    ComponentRegistrar::MODULE,
    'Tradeaze_DevFixtures',
    __DIR__
);
