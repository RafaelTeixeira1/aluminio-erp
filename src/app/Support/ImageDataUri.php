<?php

namespace App\Support;

/**
 * Converte a imagem guardada em um orçamento (data URI, base64 ou caminho) em data URI.
 *
 * O caminho vem de dados que o usuário grava, então só são aceitos arquivos de imagem
 * dentro das pastas públicas de imagens. Qualquer outro caminho (como "../.env") é ignorado.
 */
class ImageDataUri
{
    private const EXTENSIONS = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
    ];

    private const ALLOWED_DIRECTORIES = ['storage', 'images'];

    public static function resolve(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }

        $value = trim($raw);
        if ($value === '') {
            return null;
        }

        if (preg_match('#^data:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=\s]+$#', $value) === 1) {
            return $value;
        }

        if (strlen($value) > 120 && preg_match('/^[A-Za-z0-9+\/=]+$/', $value) === 1) {
            return 'data:image/png;base64,'.$value;
        }

        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
            $value = (string) parse_url($value, PHP_URL_PATH);
        }

        $path = self::allowedFile(rawurldecode($value));
        if ($path === null) {
            return null;
        }

        $content = @file_get_contents($path);

        return $content === false
            ? null
            : 'data:'.self::EXTENSIONS[strtolower(pathinfo($path, PATHINFO_EXTENSION))].';base64,'.base64_encode($content);
    }

    private static function allowedFile(string $relative): ?string
    {
        if ($relative === '' || str_contains($relative, "\0")) {
            return null;
        }

        $real = realpath(public_path(ltrim($relative, '/')));
        if ($real === false || !is_file($real)) {
            return null;
        }

        if (!array_key_exists(strtolower(pathinfo($real, PATHINFO_EXTENSION)), self::EXTENSIONS)) {
            return null;
        }

        // realpath também resolve o link public/storage -> storage/app/public.
        foreach (self::ALLOWED_DIRECTORIES as $directory) {
            $root = realpath(public_path($directory));
            if ($root !== false && str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
                return $real;
            }
        }

        return null;
    }
}
