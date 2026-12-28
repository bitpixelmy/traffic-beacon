<?php

namespace Bitpixel\TrafficBeacon\Support;

/**
 * How handing a report to the dashboard went.
 */
enum Delivery
{
    /** The dashboard took it. */
    case Sent;

    /** It couldn't be taken now (unreachable, overloaded, wrong token): worth trying again. */
    case Later;

    /** Something in it failed the dashboard's validation. */
    case Invalid;

    /** It never will be taken, such as by a dashboard without that endpoint. */
    case Rejected;
}
