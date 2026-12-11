<?php

namespace App\Http\Services;

use App\Models\EtatDesLieux;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * PDF d'un état des lieux (vue `pdf.student-inventory`), servi à l'étudiant et à l'admin (Départs).
 * Les photos sont réduites avant intégration pour garder un document léger et rapide à générer.
 */
class StudentInventoryPdfService
{
    /** Plus grand côté (px) des photos du constat et des signatures une fois intégrées au PDF. */
    private const PHOTO_MAX = 800;

    private const SIGNATURE_MAX = 500;

    public function image(?string $stored, int $max = self::PHOTO_MAX): ?string
    {
        if (! $stored) {
            return null;
        }
        // Les signatures mobiles sont enregistrées en base64, celles du web sur disque.
        if (str_starts_with($stored, 'data:')) {
            if (strlen($stored) > 3000000 || ! preg_match('#^data:image/(png|jpe?g|gif);base64,(.+)$#is', $stored, $matches)) {
                return null;
            }
            $bytes = base64_decode($matches[2], true);
        } else {
            $root = realpath(storage_path('app/public'));
            if (! $root) {
                return null;
            }
            $relative = preg_replace('#^/?storage/#', '', str_replace('\\', '/', $stored));
            $path = realpath($root.DIRECTORY_SEPARATOR.$relative);
            if (! $path || ! is_file($path) || ! str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
                return null;
            }
            $bytes = file_get_contents($path);
        }
        $mime = is_string($bytes) ? (@getimagesizefromstring($bytes)['mime'] ?? null) : null;
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/gif'], true)) {
            return null;
        }
        [$bytes, $mime] = $this->reduire($bytes, $mime, $max);

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    /**
     * Réduit une image trop grande (photo de téléphone de plusieurs Mo) : les photos deviennent des JPEG,
     * les PNG/GIF (signatures) restent en PNG pour garder la transparence. Sans GD, l'image est gardée telle quelle.
     */
    private function reduire(string $bytes, string $mime, int $max): array
    {
        if (! function_exists('imagecreatefromstring')) {
            return [$bytes, $mime];
        }
        [$largeur, $hauteur] = @getimagesizefromstring($bytes) ?: [0, 0];
        if ($largeur <= 0 || $hauteur <= 0 || ($largeur <= $max && $hauteur <= $max && strlen($bytes) <= 300000)) {
            return [$bytes, $mime];
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            return [$bytes, $mime];
        }
        $ratio = min(1, $max / max($largeur, $hauteur));
        $cible = imagescale($source, max(1, (int) round($largeur * $ratio)), max(1, (int) round($hauteur * $ratio)), IMG_BICUBIC);
        unset($source);
        if (! $cible) {
            return [$bytes, $mime];
        }
        ob_start();
        if ($mime === 'image/jpeg') {
            imagejpeg($cible, null, 75);
        } else {
            imagealphablending($cible, false);
            imagesavealpha($cible, true);
            imagepng($cible, null, 9);
        }
        $reduit = (string) ob_get_clean();
        unset($cible);
        if ($reduit === '' || strlen($reduit) >= strlen($bytes)) {
            return [$bytes, $mime];
        }

        return [$reduit, $mime === 'image/jpeg' ? 'image/jpeg' : 'image/png'];
    }

    public function document(EtatDesLieux $inventory)
    {
        $photos = [];
        $elementPhotos = [];
        foreach ($inventory->pieces as $piece) {
            foreach ($piece->images as $image) {
                $photos[$image->getKey()] = $this->image($image->chemin_fichier);
            }
            foreach ($piece->elements as $element) {
                if ($element->photo) {
                    $elementPhotos[$element->getKey()] = $this->image($element->photo);
                }
            }
        }
        $signatures = [
            'crou' => $this->image($inventory->signature_crou, self::SIGNATURE_MAX),
            'etudiant' => $this->image($inventory->signature_etudiant, self::SIGNATURE_MAX),
        ];
        $pdf = Pdf::loadView('pdf.student-inventory', compact('inventory', 'photos', 'elementPhotos', 'signatures'))
            ->setPaper('a4', 'portrait')
            ->setOptions(['defaultFont' => 'DejaVu Sans', 'isRemoteEnabled' => false, 'isPhpEnabled' => false]);
        $pdf->render();
        // Numéro de page à droite du pied de page (A4 : 595 × 842 pt).
        $dompdf = $pdf->getDomPDF();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $dompdf->getCanvas()->page_text(522, 796, 'Page {PAGE_NUM} / {PAGE_COUNT}', $font, 6, [0.33, 0.35, 0.37]);

        return $pdf;
    }
}
