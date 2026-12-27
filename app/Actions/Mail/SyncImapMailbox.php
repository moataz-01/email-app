<?php

namespace App\Actions\Mail;

use App\Models\Mailbox;
use App\Models\MailMessage;
use App\Models\MailPendingChange;
use App\Models\MailSyncState;
use App\Services\Mail\Imap\Exceptions\ImapProtocolException;
use App\Services\Mail\Imap\ImapMessageParser;
use App\Services\Mail\Imap\RawImapClient;
use App\Services\Mail\MailServerConnections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SyncImapMailbox
{
    private const MAX_BATCH_BYTES = 20_971_520;

    /** How far back the first sync of a folder reaches, by the date the server received the mail. */
    private const FIRST_SYNC_DAYS = 90;

    /**
     * The first sync stops after this many UID ranges in a row hold only older mail. One such range is not
     * enough: mail moved into the folder later keeps its old date but gets a new, high UID.
     */
    private const OLDER_RANGES_TO_STOP = 3;

    private const RANGES_PER_RUN = 10;

    public function __construct(
        private MailServerConnections $connections,
        private RawImapClient $client,
        private ImapMessageParser $parser,
        private StoreSyncedMessage $store = new StoreSyncedMessage,
    ) {}

    public function handle(Mailbox $mailbox): bool
    {
        $account = $mailbox->account;
        if (! $account->usesImap()) {
            return false;
        }
        $this->client->open($this->connections->imap($account));
        try {
            $selected = $this->client->examine($mailbox->provider_id, 5.0);
            $epoch = $selected['uid_validity'];
            $lastUid = max(0, (int) $selected['uid_next'] - 1);
            $state = MailSyncState::query()->firstOrCreate(
                ['mail_account_id' => $account->id, 'scope' => 'mailbox:'.$mailbox->id],
                ['mailbox_id' => $mailbox->id],
            );
            $epochChanged = $state->uid_validity !== $epoch;
            $cursor = ! $epochChanged && $state->cursor !== null
                ? json_decode($state->cursor, true, flags: JSON_THROW_ON_ERROR) : null;
            $high = (int) ($cursor['high'] ?? $lastUid);
            $backfill = (int) ($cursor['backfill'] ?? $lastUid);
            $scan = (int) ($cursor['scan'] ?? 1);
            // A first sync keeps only recent mail. Cursors from before the window have no `since` and fill in everything.
            $since = $cursor === null ? now()->subDays(self::FIRST_SYNC_DAYS)->toDateString() : ($cursor['since'] ?? null);
            $floor = (int) ($cursor['floor'] ?? ($since === null ? 1 : $lastUid + 1));
            $olderRanges = (int) ($cursor['older_ranges'] ?? 0);
            if ($backfill === 0 && $scan > 0) {
                // Nothing below the window was downloaded, so the flag scan starts at its lowest UID.
                $scan = max($scan, $floor);
            }
            $prepared = [];
            $scanResult = null;
            if ($lastUid > $high) {
                $end = min($lastUid, $high + 200);
                $uids = $this->client->searchUids($high + 1, $end, 5.0);
                sort($uids, SORT_NUMERIC);
                $batch = array_slice($uids, 0, 5);
                $prepared = $this->prepare($batch);
                $high = $prepared !== [] && count($uids) > count($prepared) ? (int) $prepared[array_key_last($prepared)]['uid'] : $end;
            } elseif ($backfill > 0) {
                // Ranges with nothing to download are cheap, so a few are searched in one go.
                for ($ranges = 0; $ranges < self::RANGES_PER_RUN && $backfill > 0 && $prepared === []; $ranges++) {
                    $start = max(1, $backfill - 199);
                    $uids = $this->client->searchUids($start, $backfill, 5.0, $since === null ? null : CarbonImmutable::parse($since));
                    if ($since !== null && $uids === []) {
                        if ($this->client->searchUids($start, $backfill, 5.0) !== []) {
                            $olderRanges++;
                        }
                        $backfill = $olderRanges >= self::OLDER_RANGES_TO_STOP ? 0 : $start - 1;

                        continue;
                    }
                    if ($uids !== []) {
                        $olderRanges = 0;
                        $floor = min($floor, (int) min($uids));
                    }
                    rsort($uids, SORT_NUMERIC);
                    $batch = array_slice($uids, 0, 5);
                    $prepared = $this->prepare($batch);
                    $backfill = $prepared !== [] && count($uids) > count($prepared) ? (int) $prepared[array_key_last($prepared)]['uid'] - 1 : $start - 1;
                }
            } elseif ($scan > 0 && $scan <= $lastUid) {
                $end = min($lastUid, $scan + 49);
                $responses = $this->client->fetchFlags($scan, $end, 5.0);
                $seen = [];
                $flags = [];
                foreach ($responses as $response) {
                    if (! preg_match('/^\* [0-9]+ FETCH \(/i', $response)) {
                        continue;
                    }
                    if (! preg_match('/\bUID ([0-9]+)\b/i', $response, $uidMatch)
                        || ! preg_match('/\bFLAGS \(([^)]*)\)/i', $response, $flagsMatch)) {
                        throw new ImapProtocolException;
                    }
                    $seen[] = $uidMatch[1];
                    $flags[$uidMatch[1]] = preg_split('/\s+/', trim($flagsMatch[1])) ?: [];
                }
                $scanResult = ['start' => $scan, 'end' => $end, 'seen' => $seen, 'flags' => $flags];
                $scan = $end + 1;
            }
            if ($backfill === 0 && $scan > 0) {
                $scan = max($scan, $floor);
            }
            if ($backfill === 0 && $scan > $lastUid) {
                $scan = 0;
            }
            $complete = $high >= $lastUid && $backfill === 0 && $scan === 0;
            $cursor = [...compact('high', 'backfill', 'scan', 'since', 'floor'), 'older_ranges' => $olderRanges, 'mime_version' => 1];
            DB::transaction(function () use ($state, $account, $mailbox, $epoch, $epochChanged, $prepared, $scanResult, $cursor, $complete): void {
                if ($epochChanged) {
                    DB::table('mailbox_messages')->where('mailbox_id', $mailbox->id)->delete();
                    MailMessage::query()->where('mail_account_id', $account->id)
                        ->whereDoesntHave('mailboxes')->delete();
                }
                foreach ($prepared as $entry) {
                    $this->persist($mailbox, $epoch, $entry['uid'], $entry['fetched'], $entry['parsed']);
                }
                if ($scanResult !== null) {
                    $this->reconcile($mailbox, $epoch, $scanResult);
                }
                $state->update([
                    'uid_validity' => $epoch,
                    'cursor' => json_encode($cursor, JSON_THROW_ON_ERROR),
                    'last_synced_at' => $complete ? now() : null,
                ]);
                if ($complete
                    && MailSyncState::query()->where('mail_account_id', $account->id)->whereNotNull('last_synced_at')->count()
                        === Mailbox::query()->where('mail_account_id', $account->id)->count()) {
                    $account->update(['sync_status' => 'synced', 'last_synced_at' => now(), 'sync_error' => null]);
                }
            });

            return ! $complete;
        } finally {
            $this->client->close();
        }
    }

    /**
     * @param  list<string>  $uids
     * @return list<array{uid: string, fetched: array<string, mixed>, parsed: array<string, mixed>}>
     */
    private function prepare(array $uids): array
    {
        $prepared = [];
        $totalBytes = 0;
        foreach ($uids as $uid) {
            $fetched = $this->client->fetchMessage($uid, 20.0);
            $parsed = $this->parser->parse($fetched['raw']);
            $totalBytes += strlen($fetched['raw']);
            unset($fetched['raw']);
            $prepared[] = ['uid' => $uid, 'fetched' => $fetched, 'parsed' => $parsed];
            if ($totalBytes >= self::MAX_BATCH_BYTES) {
                break;
            }
        }

        return $prepared;
    }

    /**
     * @param  array<string, mixed>  $fetched
     * @param  array<string, mixed>  $parsed
     */
    private function persist(Mailbox $mailbox, string $epoch, string $uid, array $fetched, array $parsed): void
    {
        $this->store->handle(
            $mailbox, "imap:{$mailbox->id}:{$epoch}:{$uid}", $parsed,
            isRead: $this->hasFlag($fetched['flags'], '\\Seen'),
            isStarred: $this->hasFlag($fetched['flags'], '\\Flagged'),
            uid: $uid, uidValidity: $epoch,
        );
    }

    /** @param array{start: int, end: int, seen: list<string>, flags: array<int|string, list<string>>} $scan */
    private function reconcile(Mailbox $mailbox, string $epoch, array $scan): void
    {
        $memberships = DB::table('mailbox_messages')
            ->where('mailbox_id', $mailbox->id)->where('uid_validity', $epoch)
            ->whereIn('uid', array_map(strval(...), range($scan['start'], $scan['end'])))->get();
        $waiting = $this->waitingFlagChanges($mailbox, $epoch);
        foreach ($memberships as $membership) {
            if (! in_array($membership->uid, $scan['seen'], true)) {
                DB::table('mailbox_messages')->where('mailbox_id', $mailbox->id)
                    ->where('mail_message_id', $membership->mail_message_id)->delete();
            } else {
                $flags = array_diff_key([
                    'is_read' => $this->hasFlag($scan['flags'][$membership->uid], '\\Seen'),
                    'is_starred' => $this->hasFlag($scan['flags'][$membership->uid], '\\Flagged'),
                ], $waiting[$membership->uid] ?? []);
                if ($flags !== []) {
                    MailMessage::query()->whereKey($membership->mail_message_id)->update($flags);
                }
            }
        }
        MailMessage::query()->where('mail_account_id', $mailbox->mail_account_id)
            ->whereDoesntHave('mailboxes')->delete();
    }

    /**
     * Flags changed in Letter that the server has not received yet, by UID. Sync keeps the local value
     * until the change is pushed, instead of putting back the server's older one.
     *
     * @return array<string, array<string, true>>
     */
    private function waitingFlagChanges(Mailbox $mailbox, string $epoch): array
    {
        $waiting = [];
        $changes = MailPendingChange::query()->where('mailbox_id', $mailbox->id)->where('uid_validity', $epoch)
            ->whereIn('action', MailPendingChange::FLAG_ACTIONS)->get(['uid', 'action']);
        foreach ($changes as $change) {
            $column = in_array($change->action, ['mark_read', 'mark_unread'], true) ? 'is_read' : 'is_starred';
            $waiting[$change->uid][$column] = true;
        }

        return $waiting;
    }

    /** @param list<string> $flags */
    private function hasFlag(array $flags, string $flag): bool
    {
        return in_array(strtoupper($flag), array_map(strtoupper(...), $flags), true);
    }
}
