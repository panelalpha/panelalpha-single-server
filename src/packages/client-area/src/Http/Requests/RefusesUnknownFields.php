<?php

namespace PanelAlpha\ClientArea\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A form request that refuses a field its rules do not name ({@see KnownFields}).
 *
 * @mixin FormRequest
 */
trait RefusesUnknownFields
{
    /**
     * Runs before the rules do: an oversized list is refused first ({@see KnownFields::capLists()}).
     */
    public function withValidator(Validator $validator): void
    {
        KnownFields::capLists($validator->getData(), $validator->getRules());
        KnownFields::guard($validator, $this->validationData());
    }
}
