{{-- Links between the tools. The item list lives in the browser, so it follows the visitor. --}}
<nav class="sp-tabs" aria-label="Shipping tools">
   @foreach (config('website.tools') as $tab)
   <a href="{{ route($tab['route']) }}" @if (request()->routeIs($tab['route'])) class="is-active" aria-current="page" @endif>
      <i class="fa-solid {{ $tab['icon'] }}" aria-hidden="true"></i>{{ $tab['label'] }}</a>
   @endforeach
</nav>
