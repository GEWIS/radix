<?php

namespace App\SCIM;

use ArieTimmerman\Laravel\SCIMServer\Attribute\Eloquent;
use ArieTimmerman\Laravel\SCIMServer\Exceptions\SCIMException;
use ArieTimmerman\Laravel\SCIMServer\Parser\Path;
use Illuminate\Database\Eloquent\Model;

/**
 * An Eloquent-backed attribute whose value must be unique, returning 409 as SCIM prescribes
 * instead of the package's 400 validation failure.
 */
class UniqueEloquent extends Eloquent
{
    public function add($value, Model &$object)
    {
        $this->assertUnique($value, $object);
        parent::add($value, $object);
    }

    public function replace($value, Model &$object, $path = null)
    {
        $this->assertUnique($value, $object);
        parent::replace($value, $object, $path);
    }

    public function patch($operation, $value, Model &$object, ?Path $path = null)
    {
        if (in_array($operation, ['add', 'replace'], true)) {
            $this->assertUnique($value, $object);
        }

        parent::patch($operation, $value, $object, $path);
    }

    private function assertUnique($value, Model $object): void
    {
        if (!is_string($value) || '' === $value) {
            return;
        }

        $query = $object->newQuery()->where($this->attribute, $value);
        if ($object->exists) {
            $query->where($object->getKeyName(), '<>', $object->getKey());
        }

        if ($query->exists()) {
            throw (new SCIMException(sprintf('%s is already in use', $this->name)))
                ->setCode(409)
                ->setScimType('uniqueness');
        }
    }
}
