<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Db;

/**
 * Company branding: one logo (PNG, JPG or SVG) and the company name, kept in the database / private storage and used on
 * the login page, the dashboard header and the web clock pages. The logo file lives outside the web root and is served
 * only through the "logo" page, which sends it with headers that stop an SVG from running anything.
 */
final class Branding
{
    public const MAX_BYTES = 2097152;           // 2 MB
    public const MAX_NAME = 120;
    private const TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'svg' => 'image/svg+xml'];

    private static ?array $cache = null;

    private static function dir(): string
    {
        return APP_ROOT . '/storage/branding';
    }

    private static function get(string $key): ?string
    {
        if (self::$cache === null) {
            self::$cache = [];
            try {
                foreach (Db::all('SELECT skey, svalue FROM app_settings') as $r) {
                    self::$cache[$r['skey']] = (string) $r['svalue'];
                }
            } catch (\Throwable) {                  // table not created yet (upgrade pending): fall back to the config file
            }
        }
        return self::$cache[$key] ?? null;
    }

    private static function put(string $key, ?string $value): void
    {
        Db::run('DELETE FROM app_settings WHERE skey = ?', [$key]);
        if ($value !== null && $value !== '') {
            Db::insert('app_settings', ['skey' => $key, 'svalue' => $value, 'updated_at' => date('Y-m-d H:i:s')]);
        }
        self::$cache = null;
    }

    public static function name(): string
    {
        $n = trim((string) self::get('company_name'));
        return $n !== '' ? $n : (string) Config::get('app.name', 'DTR');
    }

    public static function setName(string $name): void
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new \InvalidArgumentException('The company name is too long (' . self::MAX_NAME . ' characters at most).');
        }
        self::put('company_name', $name);
        Audit::event('settings.company_name', 'settings', null, $name);
    }

    /** @return ?array{file:string,path:string,mime:string,version:string} */
    public static function logo(): ?array
    {
        $f = self::get('company_logo');
        if ($f === null || !preg_match('/^logo\.(png|jpg|svg)$/', $f) || !is_file(self::dir() . '/' . $f)) {
            return null;
        }
        $path = self::dir() . '/' . $f;
        return ['file' => $f, 'path' => $path, 'mime' => self::TYPES[substr($f, 5)], 'version' => (string) filemtime($path)];
    }

    public static function logoUrl(): ?string
    {
        $l = self::logo();
        return $l ? 'index.php?p=logo&v=' . $l['version'] : null;
    }

    /**
     * Validate and store an uploaded logo (an entry of $_FILES). Replaces the current one.
     * @param array{name?:string,tmp_name?:string,error?:int,size?:int} $file
     */
    public static function saveLogo(array $file, bool $isUpload = true): void
    {
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            throw new \InvalidArgumentException(match ($err) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The logo is larger than the server allows. Use a file under 2 MB.',
                UPLOAD_ERR_NO_FILE => 'Choose a logo file first.',
                default => 'The logo could not be uploaded (error ' . $err . '). Try again.',
            });
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || ($isUpload && !is_uploaded_file($tmp)) || !is_file($tmp)) {
            throw new \InvalidArgumentException('The logo could not be read. Try again.');
        }
        $size = (int) filesize($tmp);
        if ($size < 1 || $size > self::MAX_BYTES) {
            throw new \InvalidArgumentException('The logo must be smaller than 2 MB.');
        }
        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        if (!isset(self::TYPES[$ext])) {
            throw new \InvalidArgumentException('Use a PNG, JPG, JPEG or SVG image.');
        }
        $data = (string) file_get_contents($tmp);
        if ($ext === 'svg') {
            self::checkSvg($data);
        } else {
            $info = @getimagesizefromstring($data);
            $type = $info[2] ?? 0;
            if (!$info || ($ext === 'png' && $type !== IMAGETYPE_PNG) || ($ext === 'jpg' && $type !== IMAGETYPE_JPEG)) {
                throw new \InvalidArgumentException('The file is not a real ' . strtoupper($ext) . ' image.');
            }
            if ($info[0] < 16 || $info[1] < 16 || $info[0] > 6000 || $info[1] > 6000) {
                throw new \InvalidArgumentException('The image must be between 16 and 6000 pixels on each side.');
            }
        }
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('storage/branding cannot be created. Make the storage folder writable by the web server.');
        }
        $name = 'logo.' . $ext;
        if (@file_put_contents($dir . '/' . $name, $data, LOCK_EX) === false) {
            throw new \RuntimeException('storage/branding is not writable. Make it writable by the web server.');
        }
        foreach (array_keys(self::TYPES) as $other) {            // only one logo is ever kept
            if ($other !== $ext) {
                @unlink($dir . '/logo.' . $other);
            }
        }
        self::put('company_logo', $name);
        Audit::event('settings.logo_upload', 'settings', null, $name . ' (' . $size . ' bytes)');
    }

    public static function removeLogo(): void
    {
        foreach (array_keys(self::TYPES) as $ext) {
            @unlink(self::dir() . '/logo.' . $ext);
        }
        self::put('company_logo', null);
        Audit::event('settings.logo_remove', 'settings');
    }

    /** An SVG is accepted only when it is plain graphics: no scripts, no embedded pages, no event handlers, no outside references. */
    public static function checkSvg(string $svg): void
    {
        $bad = new \InvalidArgumentException('This SVG cannot be used: it contains scripts or references to other files. Export a plain SVG, or use PNG.');
        if (stripos($svg, '<!ENTITY') !== false || stripos($svg, '<!DOCTYPE') !== false && stripos($svg, '[') !== false) {
            throw $bad;
        }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($svg, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || !$doc->documentElement || strtolower($doc->documentElement->localName) !== 'svg') {
            throw new \InvalidArgumentException('The file is not a valid SVG image.');
        }
        $deny = ['script', 'foreignobject', 'iframe', 'object', 'embed', 'audio', 'video', 'canvas', 'link', 'meta', 'base', 'use', 'animate', 'set', 'animatetransform', 'animatemotion', 'handler', 'listener'];
        foreach ($doc->getElementsByTagName('*') as $el) {
            $tag = strtolower($el->localName);
            if (in_array($tag, $deny, true)) {
                throw $bad;
            }
            if ($tag === 'style' && preg_match('/@import|url\s*\(\s*[\'"]?\s*(?!#|data:image\/)|expression\s*\(|javascript:/i', $el->textContent)) {
                throw $bad;
            }
            foreach ($el->attributes as $a) {
                $n = strtolower($a->nodeName);
                $v = trim((string) $a->value);
                if (str_starts_with($n, 'on')) {
                    throw $bad;
                }
                if (($n === 'href' || str_ends_with($n, ':href') || $n === 'src') && $v !== '' && !str_starts_with($v, '#') && !preg_match('#^data:image/(png|jpeg|gif|webp);base64,#i', $v)) {
                    throw $bad;
                }
                if ($n === 'style' && preg_match('/@import|url\s*\(\s*[\'"]?\s*(?!#|data:image\/)|expression\s*\(|javascript:/i', $v)) {
                    throw $bad;
                }
            }
        }
        $w = $doc->documentElement;
        if (!$w->hasAttribute('viewBox') && !($w->hasAttribute('width') && $w->hasAttribute('height'))) {
            throw new \InvalidArgumentException('The SVG needs a viewBox (or width and height) so it can be scaled.');
        }
    }
}
