<?php

namespace CataloguePhotos;

use DOMDocument;
use DOMXPath;
use WP_Error;
use ZipArchive;

final class StudioDocument
{
    private const MAX_TEXT_BYTES = 64 * 1024;
    private const MAX_DOCX_BYTES = 2 * 1024 * 1024;
    private const MAX_XML_BYTES = 1024 * 1024;
    public const MAX_CHARACTERS = 8000;

    public static function upload(array $file): array|WP_Error
    {
        if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name']) || !is_string($file['name'] ?? null)) {
            return new WP_Error('studio_upload_failed', __('The studio guide could not be uploaded. Choose the file again.', 'catalogue-photos'));
        }

        return self::read($file['tmp_name'], $file['name']);
    }

    private static function read(string $path, string $filename): array|WP_Error
    {
        $name = sanitize_file_name(wp_basename($filename));
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($extension, ['txt', 'md', 'docx'], true)) {
            return new WP_Error('studio_document_format', __('Choose a .txt, .md, or .docx studio guide.', 'catalogue-photos'));
        }
        $size = filesize($path);
        $limit = $extension === 'docx' ? self::MAX_DOCX_BYTES : self::MAX_TEXT_BYTES;
        if (!$size || $size > $limit) {
            return new WP_Error('studio_document_size', __('Choose a nonempty guide of up to 64 KB for text or 2 MB for Word.', 'catalogue-photos'));
        }

        $text = $extension === 'docx' ? self::wordText($path) : file_get_contents($path, false, null, 0, $limit + 1);
        if (is_wp_error($text)) {
            return $text;
        }
        if (!is_string($text) || !preg_match('//u', $text) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)) {
            return new WP_Error('studio_document_text', __('The studio guide must contain readable UTF-8 text.', 'catalogue-photos'));
        }
        $text = trim(str_replace(["\r\n", "\r"], "\n", preg_replace('/^\x{FEFF}/u', '', $text)));
        if ($text === '' || mb_strlen($text, 'UTF-8') > self::MAX_CHARACTERS) {
            return new WP_Error('studio_document_length', __('The studio guide must contain between 1 and 8,000 characters.', 'catalogue-photos'));
        }

        return ['studio_document' => $text, 'studio_document_name' => $name];
    }

    private static function wordText(string $path): string|WP_Error
    {
        if (!class_exists(ZipArchive::class) || !class_exists(DOMDocument::class)) {
            return new WP_Error('studio_word_support', __('Word import needs PHP Zip and DOM. Save the guide as UTF-8 .txt or .md and upload it again.', 'catalogue-photos'));
        }
        $invalid = new WP_Error('studio_word_document', __('Could not read the Word document body. Save a smaller copy as .docx or .txt and try again.', 'catalogue-photos'));
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return $invalid;
        }
        try {
            $part = $zip->statName('word/document.xml');
            if (!$part || $part['size'] < 1 || $part['size'] > self::MAX_XML_BYTES) {
                return $invalid;
            }
            $xml = $zip->getFromName('word/document.xml', self::MAX_XML_BYTES + 1);
        } finally {
            $zip->close();
        }
        // Read only the main Word body. Reject DTDs and encoded/binary XML before parsing.
        if (!is_string($xml) || strlen($xml) !== $part['size'] || str_contains($xml, "\0")
            || !preg_match('//u', $xml) || stripos($xml, '<!DOCTYPE') !== false) {
            return $invalid;
        }
        $document = new DOMDocument();
        if (!$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return $invalid;
        }
        $ns = $document->documentElement->namespaceURI;
        if (!in_array($ns, ['http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'http://purl.oclc.org/ooxml/wordprocessingml/main'], true)) {
            return $invalid;
        }
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', $ns);
        $text = '';
        foreach ($xpath->query('/w:document/w:body//*[self::w:p or self::w:t or self::w:tab or self::w:br or self::w:cr]') as $node) {
            $text .= match ($node->localName) {
                't' => $node->textContent,
                'tab' => "\t",
                default => "\n",
            };
            if (strlen($text) > self::MAX_TEXT_BYTES) {
                return $invalid;
            }
        }

        return $text;
    }
}
