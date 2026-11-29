<?php

namespace App\Enums;

enum SiteStatus: string
{
    /** The first setup is running. */
    case Creating = 'creating';
    case Active = 'active';
    /** The first setup failed. Later deploy failures leave the site active. */
    case Failed = 'failed';
    case Deleting = 'deleting';
}
