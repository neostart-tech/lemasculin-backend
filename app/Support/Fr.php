<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Validation avec messages en français (le projet n'embarque pas de fichiers de langue). */
class Fr
{
    public static function messages(): array
    {
        return [
            'required' => 'Ce champ est obligatoire.',
            'required_without' => 'Ce champ est obligatoire.',
            'string' => 'Cette valeur n’est pas valide.',
            'max' => 'Cette valeur est trop longue ou trop élevée (maximum :max).',
            'min' => 'Cette valeur est trop courte ou trop basse (minimum :min).',
            'between' => 'Cette valeur doit être comprise entre :min et :max.',
            'integer' => 'Indiquez un nombre entier.',
            'numeric' => 'Indiquez un nombre.',
            'gt' => 'Cette valeur est trop basse.',
            'in' => 'Cette valeur n’est pas autorisée.',
            'date' => 'Cette date n’est pas valide.',
            'date_format' => 'Ce format n’est pas valide.',
            'after_or_equal' => 'Choisissez un jour à partir d’aujourd’hui.',
            'image' => 'Le fichier doit être une image.',
            'mimes' => 'Formats acceptés : jpg, jpeg, png, webp.',
            'uploaded' => 'Le fichier n’a pas pu être envoyé (5 Mo au maximum).',
            'url' => 'Cette adresse n’est pas valide.',
            'boolean' => 'Cette valeur doit être oui ou non.',
            'array' => 'Cette liste n’est pas valide.',
            'exists' => 'Cet élément n’existe plus.',
            'regex' => 'Ce format n’est pas valide.',
            'distinct' => 'Cette valeur est en double.',
            'unique' => 'Cette valeur existe déjà.',
        ];
    }

    /** Valide la requête et renvoie les seules données validées (422 {message, errors} sinon). */
    public static function validate(Request $request, array $rules, array $custom = []): array
    {
        return Validator::make($request->all(), $rules, array_merge(self::messages(), $custom))->validate();
    }
}
