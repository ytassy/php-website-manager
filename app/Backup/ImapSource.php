<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use DirectoryTree\ImapEngine\Mailbox;
use DirectoryTree\ImapEngine\Message;
use WebsiteManager\Support\AtomicFile;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;

/** Miroir IMAP incrémental append-only. */
final class ImapSource
{
    /** @param array<string, mixed> $source
     *  @return array<string, mixed>
     */
    public function sync(array $source, string $mirrorRoot): array
    {
        foreach (['host', 'username', 'password'] as $key) {
            if (!is_string($source[$key] ?? null) || $source[$key] === '') {
                throw new BackupException('Configuration IMAP incomplète : ' . $key . '.');
            }
        }
        $mirrorId = preg_replace('/[^a-z0-9._-]+/i', '-', (string) ($source['mirror_id'] ?? $source['id'] ?? 'mail'));
        if (!is_string($mirrorId) || $mirrorId === '') $mirrorId = 'mail';
        $mirror = rtrim($mirrorRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $mirrorId;
        Paths::directory($mirror);
        $indexPath = $mirror . DIRECTORY_SEPARATOR . 'index.json';
        $index = is_file($indexPath) ? JsonFile::read($indexPath, 4 * 1024 * 1024) : ['schema' => 1, 'account' => (string) $source['username'], 'folders' => []];
        $mailbox = new Mailbox([
            'host' => (string) $source['host'],
            'port' => (int) ($source['port'] ?? 993),
            'username' => (string) $source['username'],
            'password' => (string) $source['password'],
            'encryption' => (string) ($source['encryption'] ?? 'ssl'),
            'validate_cert' => (bool) ($source['validate_cert'] ?? true),
            'timeout' => (int) ($source['timeout'] ?? 30),
        ]);
        $newMessages = 0;
        $totalBytes = 0;
        $warnings = [];
        try {
            $mailbox->connect();
            $wanted = $source['folders'] ?? null;
            $excluded = is_array($source['exclude_folders'] ?? null) ? $source['exclude_folders'] : [];
            $folders = [];
            foreach ($mailbox->folders()->get() as $folder) {
                $path = $folder->path();
                if (is_array($wanted) && $wanted !== [] && !in_array($path, $wanted, true)) continue;
                if (in_array($path, $excluded, true)) continue;
                $folders[$path] = $folder;
            }
            foreach ($folders as $path => $folder) {
                $status = $folder->status();
                $uidValidity = (int) ($status['UIDVALIDITY'] ?? $status['uidvalidity'] ?? 0);
                $record = is_array($index['folders'][$path] ?? null) ? $index['folders'][$path] : ['uidvalidity' => 0, 'last_uid' => 0, 'messages' => []];
                if ((int) ($record['uidvalidity'] ?? 0) !== $uidValidity) {
                    $record = ['uidvalidity' => $uidValidity, 'last_uid' => 0, 'messages' => []];
                }
                $folderDir = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $path) ?: 'folder';
                $folderDir = substr(sha1($path), 0, 8) . '-' . trim($folderDir, '_');
                $folderPath = $mirror . DIRECTORY_SEPARATOR . $folderDir;
                Paths::directory($folderPath);
                $query = $folder->messages()->withHeaders()->withFlags()->withBody();
                $lastUid = (int) ($record['last_uid'] ?? 0);
                if ($lastUid > 0) $query->uid($lastUid + 1, INF);
                $known = [];
                foreach ($record['messages'] as $message) {
                    if (is_array($message) && isset($message['uid'])) $known[(int) $message['uid']] = $message;
                }
                /** @var Message $message */
                foreach ($query->get() as $message) {
                    $uid = $message->uid();
                    $head = $message->head();
                    $body = $message->body();
                    $raw = $head . "\r\n\r\n" . $body;
                    $hash = hash('sha256', $raw);
                    $filename = sprintf('%08d-%s.eml', $uid, substr($hash, 0, 16));
                    AtomicFile::write($folderPath . DIRECTORY_SEPARATOR . $filename, $raw, 0600);
                    $known[$uid] = [
                        'uid' => $uid,
                        'file' => $folderDir . '/' . $filename,
                        'message_id' => $message->messageId(),
                        'date' => $message->date()?->toIso8601String(),
                        'flags' => $message->flags(),
                        'size' => strlen($raw),
                        'sha256' => $hash,
                        'deleted_on_server_at' => null,
                    ];
                    ++$newMessages;
                    $totalBytes += strlen($raw);
                    if ($uid > $lastUid) $lastUid = $uid;
                }
                $allUids = [];
                foreach ($folder->messages()->uids() as $uid) $allUids[(int) $uid] = true;
                foreach ($known as $uid => &$message) {
                    if (!isset($allUids[$uid])) {
                        if (!array_key_exists('deleted_on_server_at', $message) || $message['deleted_on_server_at'] === null) {
                            $message['deleted_on_server_at'] = gmdate('c');
                        }
                        $keepDeleted = (bool) ($source['keep_deleted'] ?? true);
                        if (!$keepDeleted && isset($message['file'])) {
                            @unlink($mirror . DIRECTORY_SEPARATOR . $message['file']);
                        }
                    } else {
                        $message['deleted_on_server_at'] = null;
                    }
                }
                unset($message);
                $record = [
                    'uidvalidity' => $uidValidity,
                    'last_uid' => $lastUid,
                    'messages' => array_values($known),
                ];
                $index['folders'][$path] = $record;
            }
            JsonFile::write($indexPath, $index, 0600);
        } catch (\Throwable $error) {
            $warnings[] = $error->getMessage();
            throw new BackupException('Synchronisation IMAP impossible : ' . $error->getMessage());
        } finally {
            try { $mailbox->disconnect(); } catch (\Throwable) {}
        }
        return ['file_count' => $newMessages, 'total_bytes' => $totalBytes, 'warnings' => $warnings, 'complete' => true, 'mirror' => $mirror];
    }
}
