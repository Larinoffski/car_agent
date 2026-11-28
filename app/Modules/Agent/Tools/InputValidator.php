<?php

namespace App\Modules\Agent\Tools;

use JsonException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use stdClass;

/**
 * Checks the input of a tool call against the JSON Schema of the tool, before the tool sees it. The messages name
 * the property and what is wrong with it, so they can go back to the model as they are.
 */
final class InputValidator
{
    /** More errors than this add no information for the model. */
    private const int MAX_ERRORS = 5;

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<array-key, mixed>  $input
     * @return list<string> Empty when the input is valid.
     */
    public function errors(array $schema, array $input): array
    {
        try {
            // The validator wants objects: an empty input is the empty object, not an empty list.
            $data = $input === [] ? new stdClass : json_decode(json_encode($input, JSON_THROW_ON_ERROR), false, 32, JSON_THROW_ON_ERROR);
            $schemaObject = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['The input is not valid JSON.'];
        }

        if (! is_object($schemaObject)) {
            return ['The tool schema is not an object.'];
        }

        $validator = new Validator(max_errors: self::MAX_ERRORS);
        $error = $validator->validate($data, $schemaObject)->error();
        if ($error === null) {
            return [];
        }

        /** @var array<string, list<string>> $keyed */
        $keyed = (new ErrorFormatter)->formatKeyed($error);
        $messages = [];
        foreach ($keyed as $path => $list) {
            foreach ($list as $message) {
                $messages[] = ($path === '/' || $path === '' ? 'input' : "input{$path}").': '.$message;
            }
        }

        return array_slice($messages, 0, self::MAX_ERRORS);
    }
}
