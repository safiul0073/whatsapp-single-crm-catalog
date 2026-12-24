{{-- Email clients ignore stylesheets, so emails are styled inline like the other templates here. --}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $mailSubject }}</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333; max-width: 600px; margin: 0 auto; padding: 20px;">
    <div style="white-space: pre-wrap;">{{ $mailMessage }}</div>

    @foreach($products as $product)
        <table role="presentation" cellpadding="0" cellspacing="0" style="width: 100%; margin-top: 16px; border: 1px solid #e5e5e5; border-radius: 8px;">
            <tr>
                @if($product['image'])
                    <td style="width: 96px; padding: 12px;"><a href="{{ $product['url'] }}"><img src="{{ url($product['image']) }}" alt="{{ $product['title'] }}" width="96" style="display: block; border-radius: 6px;"></a></td>
                @endif
                <td style="padding: 12px; vertical-align: top;">
                    <a href="{{ $product['url'] }}" style="color: #111; font-weight: bold; text-decoration: none;">{{ $product['title'] }}</a><br>
                    <span>{{ $product['price'] }}</span><br>
                    <a href="{{ $product['url'] }}">{{ __('View product') }}</a>
                </td>
            </tr>
        </table>
    @endforeach

    <p style="margin-top: 24px;">{{ $storeName }}</p>
    <p style="margin-top: 24px; border-top: 1px solid #e5e5e5; padding-top: 12px; font-size: 12px; color: #777;">
        {{ __('You get this because you ordered from :store.', ['store' => $storeName]) }}
        <a href="{{ $unsubscribeUrl }}" style="color: #777;">{{ __('Stop these emails') }}</a>
    </p>
</body>
</html>
