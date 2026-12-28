@php
  use App\Support\MailFormat as F;
  $rate = rtrim(rtrim(number_format($feeRate, 2), '0'), '.');
  // An invoice can also carry a fee on OPEN positions' unrealized profit; the
  // email lists it on its own line so the total always equals its rows.
  $openFee = (float) ($unrealizedFee ?? 0);
  $openRate = rtrim(rtrim(number_format((float) ($unrealizedRate ?? 0), 2), '0'), '.');
  // Fees too small to bill in their own month, now part of this total.
  $earlier = (float) ($earlierFees ?? 0);
  $monthFee = round($amount - $openFee - $earlier, 2);
  $itemised = $openFee > 0 || $earlier > 0;
@endphp
@extends('emails.layout', [
  'title' => 'Your Pixel Alpha invoice',
  'kicker' => 'Invoice · '.$period,
  'preheader' => 'Your '.$period.' invoice is ready: '.F::money($amount).', due '.$dueDate.'.',
])

@section('content')
  <h1 style="margin:0 0 14px;font-size:22px;line-height:1.3;font-weight:800;letter-spacing:-0.02em;color:#111827;">
    Your {{ $period }} invoice is ready
  </h1>

  <p style="margin:0 0 20px;font-size:15px;line-height:1.7;color:#374151;">
    @if ($monthFee <= 0 && $openFee <= 0)
      Hi {{ $name }}, there is no new fee for {{ $period }}. This bill is for small fees from earlier months.
    @else
    Hi {{ $name }}, the strategies made you new profit in {{ $period }}.
    @if ($openFee > 0)
      Our fee is {{ $rate }}% of that profit, plus {{ $openRate }}% of the profit still open at month end.
    @else
      Our fee is {{ $rate }}% of that profit — nothing on anything else.
    @endif
    @if ($earlier > 0)
      It also includes {{ F::money($earlier) }} of fees from earlier months that were too small to bill then.
    @endif
    @endif
  </p>

  @include('emails.partials.facts', ['rows' => array_values(array_filter([
      $monthFee > 0 || $openFee > 0 ? ['Profit on closed trades, after exchange fees', F::money($profit), ['color' => '#15803d', 'strong' => true]] : null,
      $monthFee > 0 || $openFee > 0 ? ['Pixel Alpha fee ('.$rate.'%)', F::money($monthFee), $itemised ? [] : ['strong' => true]] : null,
      $openFee > 0 ? ['Open positions ('.$openRate.'% of '.F::money((float) ($unrealizedProfit ?? 0)).')', F::money($openFee)] : null,
      $earlier > 0 ? ['Small fees from earlier months', F::money($earlier)] : null,
      $itemised ? ['Total due', F::money($amount), ['strong' => true]] : null,
      ['Due by', $dueDate],
      ['Invoice', '#'.$invoiceId, ['mono' => true]],
  ]))])

  @include('emails.partials.button', ['url' => $invoiceUrl, 'label' => 'View and pay invoice →'])

  <p style="margin:0 0 20px;font-size:13px;line-height:1.7;color:#6b7280;">
    You pay in USDT (TRC-20) straight from your dashboard. A month is billed only when your
    account ends it above its previous high — a losing month is never invoiced, and losses are recovered
    before a fee is due again.
  </p>
@endsection
