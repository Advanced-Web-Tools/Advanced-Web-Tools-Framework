<?php

namespace database\query;

/** Values evaluated by the record store when a record is updated. */
enum GeneratedValue
{
    case CurrentTimestamp;
}
