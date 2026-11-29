<?php

namespace App\Enums;

enum ServerStatus: string
{
    case Connecting = 'connecting';
    case Provisioning = 'provisioning';
    case Active = 'active';
    case Failed = 'failed';

    /** Everything the panel set up is being removed from the server. */
    case Wiping = 'wiping';

    /** Everything the panel set up is gone, including its SSH key. Only removal from the panel is left. */
    case Wiped = 'wiped';
}
