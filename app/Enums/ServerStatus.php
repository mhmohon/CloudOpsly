<?php

namespace App\Enums;

enum ServerStatus: string
{
    case Connecting = 'connecting';
    case Provisioning = 'provisioning';
    case Active = 'active';
    case Failed = 'failed';
}
