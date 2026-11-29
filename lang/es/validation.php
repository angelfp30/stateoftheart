<?php

return [
    'required' => 'El campo :attribute es obligatorio.', 'string' => 'El campo :attribute debe ser texto.', 'email' => 'Introduce un correo electrónico válido.', 'confirmed' => 'La confirmación de :attribute no coincide.', 'unique' => 'El valor de :attribute ya está registrado.', 'current_password' => 'La contraseña actual es incorrecta.',
    'min' => ['string' => 'El campo :attribute debe tener al menos :min caracteres.', 'array' => 'Selecciona al menos :min elementos.', 'numeric' => 'El campo :attribute debe ser al menos :min.'],
    'max' => ['string' => 'El campo :attribute no debe superar :max caracteres.', 'array' => 'El campo :attribute no debe superar :max elementos.', 'numeric' => 'El campo :attribute no debe superar :max.', 'file' => 'El archivo no debe superar :max KiB.'],
    'password' => ['mixed' => 'La contraseña debe incluir una mayúscula y una minúscula.', 'numbers' => 'La contraseña debe incluir un número.', 'letters' => 'La contraseña debe incluir una letra.'],
    'uuid' => 'El identificador de solicitud no es válido.', 'integer' => 'El campo :attribute debe ser un número entero.', 'array' => 'El campo :attribute debe ser una lista.', 'distinct' => 'La selección contiene elementos repetidos.', 'accepted' => 'Debes aceptar :attribute.',
    'attributes' => ['name' => 'nombre', 'email' => 'correo electrónico', 'password' => 'contraseña', 'current_password' => 'contraseña actual', 'documents' => 'documentos', 'title' => 'título', 'research_topic' => 'tema de investigación'],
];
