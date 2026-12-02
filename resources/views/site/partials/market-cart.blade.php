{{--
   The KASAROSE MARKET cart mark (config/group.php `symbol`) on a white chip, so it reads on any background.
   @include('site.partials.market-cart', ['class' => 'market-cart--lg']) — sits beside the company's name, so it is decorative.
--}}
<span class="market-cart {{ $class ?? '' }}" aria-hidden="true"><img src="{{ asset('site/'.collect(config('group.companies'))->firstWhere('key', 'kasarose-market')['symbol']) }}" alt="" width="480" height="288"></span>
