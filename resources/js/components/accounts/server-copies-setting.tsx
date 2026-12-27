import InputError from '@/components/input-error';
import { Label } from '@/components/ui/label';

const REMOVAL_PERIODS = [7, 14, 30, 90];

/** Whether Letter leaves a POP3 account's messages on the server, or removes them some days after downloading. */
export function ServerCopiesSetting({
    error,
    defaultDays = null,
}: {
    error?: string;
    defaultDays?: number | null;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor="pop3_delete_after_days">Copies on the server</Label>
            <select
                id="pop3_delete_after_days"
                name="pop3_delete_after_days"
                defaultValue={defaultDays === null ? '' : String(defaultDays)}
                aria-describedby="pop3_delete_after_days-hint"
                aria-invalid={!!error}
                className="bg-background focus-visible:ring-ring h-10 rounded-md border px-3 text-sm focus-visible:ring-2"
            >
                <option value="">Keep them (recommended)</option>
                {REMOVAL_PERIODS.map((days) => (
                    <option key={days} value={days}>
                        Remove {days} days after downloading
                    </option>
                ))}
            </select>
            <p
                id="pop3_delete_after_days-hint"
                className="text-muted-foreground text-xs leading-5"
            >
                Letter keeps every message it downloads. Once it removes the
                server copy, Letter has the only copy, and removing this account
                from Letter deletes those messages for good.
            </p>
            <InputError message={error} />
        </div>
    );
}
