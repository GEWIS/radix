<?php

namespace App\SCIM;

use ArieTimmerman\Laravel\SCIMServer\Attribute\Eloquent;

/**
 * Reads an identifier as the string SCIM expects, even though SQLite returns the integer.
 */
class StringEloquent extends Eloquent
{
    protected function doRead(&$object, $attributes = [])
    {
        $value = parent::doRead($object, $attributes);

        return null === $value ? null : (string) $value;
    }
}
