<?php

namespace App\Support;

enum CustomerActionReason: string
{
    case GoogleReconnect = 'google_reconnect';
    case GooglePropertyAccess = 'google_property_access';
    case PublishingMissing = 'publishing_missing';
    case PublishingDestination = 'publishing_destination';
    case WordPressAuthor = 'wordpress_author';
    case WordPressAction = 'wordpress_action';
}
