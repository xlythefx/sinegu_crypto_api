@extends('emails.layout', [
  'title' => 'Payment claim to check',
  'kicker' => 'Team notice · Payment claim',
  'preheader' => $claimantName.' says a '.$amount.' '.$asset.' payment is theirs. Nothing is settled until someone checks.',
])

@section('content')
  <h1 style="margin:0 0 14px;font-size:22px;line-height:1.3;font-weight:800;letter-spacing:-0.02em;color:#111827;">
    A payment claim is waiting for a check
  </h1>

  <p style="margin:0 0 20px;font-size:15px;line-height:1.7;color:#374151;">
    {{ $claimantName }} entered the transaction ID of a payment of
    <strong style="color:#111827;">{{ $amount }} {{ $asset }}</strong> and says it pays their invoice.
    Our system had not matched this payment to their invoice, so it did not confirm it by itself.
    The invoice is still unpaid.
  </p>

  <p style="margin:0 0 20px;font-size:15px;line-height:1.7;color:#374151;">
    A transaction ID is public, so it is not proof on its own. Ask {{ $claimantName }} for the withdrawal
    record from their exchange or wallet (it shows the transaction ID, amount and time). If it is theirs,
    match the payment to their invoice on Crypto Transfers. If it is not, close the claim there.
  </p>

  @include('emails.partials.facts', ['rows' => [
      ['Payment', $amount.' '.$asset.' · '.$network, ['strong' => true]],
      ['Transaction ID', $txHash, ['mono' => true]],
      ['Received', $receivedAt],
      ['Claimed by', $claimantName.' · invoice #'.$claimantInvoiceId.' ('.$claimantPeriod.')', ['strong' => true]],
      ['Invoice amount', '$'.$invoiceAmount],
      ['Their email', $claimantEmail, ['href' => 'mailto:'.$claimantEmail]],
      ['Claimed', $claimedAt],
  ]])

  @include('emails.partials.button', ['url' => $reviewUrl, 'label' => 'Check on Crypto Transfers →'])
@endsection

@section('footnote')
  Team notice — sent to the Pixel Alpha team, never to customers.
@endsection
