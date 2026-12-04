<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\ApiException;
use UniPrint\Core\Config;
use UniPrint\Core\Database;
use UniPrint\Core\Request;
use UniPrint\Core\Response;
use UniPrint\Services\PdfInspector;

/**
 * POST /api/files — upload a document (multipart/form-data, field name "file").
 *
 * This is the only endpoint that does NOT take JSON: files are sent as multipart/form-data.
 * The server checks the real file type (not just the extension), counts the pages itself,
 * and stores the file under a random name in storage/uploads (blocked from the web).
 */
final class FileController
{
    private const ALLOWED = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    public function upload(Request $r): Response
    {
        $file = $_FILES['file'] ?? null;
        if (!$file || !is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw ApiException::validation(['file' => 'Choose a PDF, JPG or PNG file. Send it as multipart/form-data with the field name "file".']);
        }
        $maxMb = (int) Config::get('uploads.max_mb', 25);
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file['size'] > $maxMb * 1024 * 1024) {
            throw ApiException::validation(['file' => "The file is too large. The limit is {$maxMb} MB."]);
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw ApiException::badRequest('The upload failed (error code ' . $file['error'] . '). Please try again.');
        }

        // Check the real content type from the file bytes ("magic numbers"), not the extension.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
        if (!isset(self::ALLOWED[$mime])) {
            throw ApiException::validation(['file' => 'Only PDF, JPG and PNG files can be printed. Export Word or PowerPoint files to PDF first.']);
        }

        $source = 'server';
        if ($mime === 'application/pdf') {
            if (!PdfInspector::isPdf($file['tmp_name'])) {
                throw ApiException::validation(['file' => 'This PDF looks damaged. Try exporting it again.']);
            }
            $pages = PdfInspector::countPages($file['tmp_name']);
            if ($pages === null) {
                // Fall back to the count PDF.js computed in the browser.
                $clientCount = filter_var($_POST['client_page_count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2000]]);
                if ($clientCount === false || $clientCount === null) {
                    throw ApiException::validation(['file' => 'Could not count the pages of this PDF.']);
                }
                $pages = $clientCount;
                $source = 'client';
            }
        } else {
            $pages = 1;   // an image prints as one page
        }
        if ($pages > 2000) {
            throw ApiException::validation(['file' => 'Documents over 2,000 pages are not supported.']);
        }

        $stored = bin2hex(random_bytes(16)) . '.' . self::ALLOWED[$mime];
        $dir = UNIPRINT_ROOT . '/storage/uploads';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        if (!move_uploaded_file($file['tmp_name'], "$dir/$stored")) {
            throw new ApiException(500, 'storage_error', 'Could not save the file on the server.');
        }

        $original = mb_substr(basename((string) $file['name']), 0, 200);
        $id = Database::insert('files', [
            'user_id' => $r->userId(),
            'original_name' => $original,
            'stored_name' => $stored,
            'mime' => $mime,
            'size_bytes' => (int) $file['size'],
            'page_count' => $pages,
            'page_count_source' => $source,
            'sha256' => hash_file('sha256', "$dir/$stored"),
        ]);

        return Response::created(['file' => [
            'id' => $id,
            'name' => $original,
            'mime' => $mime,
            'size_bytes' => (int) $file['size'],
            'page_count' => $pages,
            'page_count_source' => $source,
        ]]);
    }
}
