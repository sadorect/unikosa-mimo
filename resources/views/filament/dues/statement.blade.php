@php($fmt = fn (int $k) => \App\Models\DuesLedgerEntry::naira(abs($k)))
<div style="font-size: 0.875rem;">
    @if ($lines->isEmpty())
        <p>No dues entries. The member may have no set, or is not approved.</p>
    @else
        <div style="overflow-x: auto;">
            <table style="width: 100%; border-collapse: collapse;">
                <thead>
                    <tr style="text-align: left; border-bottom: 1px solid rgba(127,127,127,.3);">
                        <th style="padding: 4px 8px;">Item</th>
                        <th style="padding: 4px 8px; text-align: right;">Charge</th>
                        <th style="padding: 4px 8px; text-align: right;">Paid / credit</th>
                        <th style="padding: 4px 8px; text-align: right;">Balance</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr style="border-bottom: 1px solid rgba(127,127,127,.15);">
                            <td style="padding: 4px 8px;">
                                {{ $line['description'] }}
                                @if ($line['paid_on'] || $line['reference'] || $line['recorded_by'])
                                    <div style="opacity: .65; font-size: .75rem;">
                                        {{ collect([$line['paid_on'], $line['method'], $line['reference'] ? 'ref '.$line['reference'] : null, $line['recorded_by'] ? 'by '.$line['recorded_by'] : null])->filter()->implode(' · ') }}
                                    </div>
                                @endif
                            </td>
                            <td style="padding: 4px 8px; text-align: right;">{{ $line['amount'] > 0 ? $fmt($line['amount']) : '' }}</td>
                            <td style="padding: 4px 8px; text-align: right;">{{ $line['amount'] < 0 ? $fmt($line['amount']) : '' }}</td>
                            <td style="padding: 4px 8px; text-align: right;">{{ $line['balance'] < 0 ? $fmt($line['balance']).' CR' : $fmt($line['balance']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <p style="margin-top: 12px; font-weight: 600;">{{ \App\Filament\Resources\DuesBalanceResource::balanceLabel($balance) }}</p>
</div>
