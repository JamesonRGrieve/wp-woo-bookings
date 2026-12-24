<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Sessions;

/** Why there are as many seats left as there are. */
enum Limit: string
{
    case Session = 'session';
    case Room = 'room';
}
