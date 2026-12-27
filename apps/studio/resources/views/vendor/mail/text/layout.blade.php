@if($showBrand ?? true)
{{ $brand ?? config('app.name') }}

@endif
{!! strip_tags($slot) !!}
@isset($subcopy)

{!! strip_tags($subcopy) !!}
@endisset
@if(! empty($mailFooter))

{!! strip_tags(str_replace('<br>', "\n", $mailFooter)) !!}
@endif
