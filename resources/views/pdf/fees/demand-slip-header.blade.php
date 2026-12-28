{{-- The school's header on a fee demand slip. Its pictures are kept once for the whole print (FeeDemandSlipService::pdf). --}}
@php use App\Support\Printing\PrintablePdf; @endphp
@if (! empty($head['image']))
    @include('pdf.partials.header-image', ['image' => $head['image'], 'src' => PrintablePdf::imageToken($head['image']), 'width' => 94, 'max' => 20, 'fit' => true, 'gap' => '1mm', 'alt' => $head['name']])
@else
    <div class="school">
        @if (! empty($head['logo']))<img src="{{ PrintablePdf::imageToken($head['logo']) }}" alt="" style="float: left; max-height: 32px; max-width: 40px;">@endif
        <div class="name">{{ $head['name'] }}</div>
        @foreach ($head['lines'] as $l)
            <div class="line">{{ $l }}</div>
        @endforeach
    </div>
@endif
