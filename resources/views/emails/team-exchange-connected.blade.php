@php use App\Support\MailFormat as F; @endphp
@extends('emails.layout', [
  'title' => 'Exchange connected',
  'kicker' => 'Team notice · Exchange connected',
  'preheader' => $name.' connected '.$exchange.' ('.$mode.').',
])

@section('content')
  <h1 style="margin:0 0 14px;font-size:22px;line-height:1.3;font-weight:800;letter-spacing:-0.02em;color:#111827;">
    {{ $name }} connected {{ $exchange }}
  </h1>

  <p style="margin:0 0 20px;font-size:15px;line-height:1.7;color:#374151;">
    @if ($stillOff)
      The account was connected, but it does not trade.
    @elseif ($mode === 'Demo')
      A demo (test-money) account was connected. It trades on the exchange's test network and is never invoiced.
    @else
      A live account was connected. It starts receiving trades once its deposit reaches the minimum.
    @endif
  </p>

  @if ($stillOff)
    <p style="margin:0 0 20px;padding:12px 14px;border-radius:10px;background:#fffbeb;border:1px solid #fde68a;font-size:14px;line-height:1.7;color:#92400e;">
      <strong>Trading is still OFF.</strong> This customer's account was switched off by hand by the team, and connecting
      again does not switch it on. If they should trade, switch the account on in
      <a href="{{ $keysUrl }}" style="color:#92400e;">API Keys</a>.
    </p>
  @endif

  @include('emails.partials.facts', ['rows' => [
      ['Customer', $name, ['strong' => true]],
      ['Email', $email, ['href' => 'mailto:'.$email]],
      ['Exchange', $exchange.' · '.$mode],
      ['Balance', $balance === null ? 'Not read yet — shows within a few minutes' : F::money($balance)],
      ['Connected', $connectedAt],
      ['Account ID', $uniId, ['mono' => true]],
  ]])

  @include('emails.partials.button', ['url' => $userUrl, 'label' => 'Open customer →'])
@endsection

@section('footnote')
  Team notice — sent to the Pixel Alpha team, never to customers.
@endsection
