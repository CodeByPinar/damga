<?php
declare(strict_types=1);

namespace Damga;

final class HttpError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message !== '' ? $message : match ($status) {
            403 => 'Bu işlem için yetkiniz yok.',
            404 => 'Sayfa bulunamadı.',
            405 => 'Bu yöntem desteklenmiyor.',
            419 => 'Oturum doğrulaması başarısız. Sayfayı yenileyip tekrar deneyin.',
            429 => 'Çok fazla deneme. Biraz sonra tekrar deneyin.',
            default => 'Beklenmeyen bir hata oluştu.',
        });
    }
}
