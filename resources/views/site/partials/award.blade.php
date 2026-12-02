{{-- Award clip (November 2026). Used on the homepage and the About page. --}}
   <!-- Award Section Start -->
   <section class="ksr-award sec-padding" aria-labelledby="award-title">
      <div class="container">
         <div class="row align-items-center justify-content-center gy-5">
            <div class="col-lg-6">
               <span class="ksr-award__badge"><i class="fa-solid fa-trophy" aria-hidden="true"></i> Award &middot; November 2026</span>
               <h2 class="sec-title" id="award-title">KASAROSE LOGISTICS is an award winner.</h2>
               <p class="lead">We were called up to receive an award this November, and we took the certificate home
                  with pride.</p>
               <p>Thank you to every family and business that trusts us with their boxes, and to our crews in the
                  United States and Ghana. This one belongs to all of you.</p>
               <a href="{{ route('quote') }}" class="btn btn-primary mt-3">Ship With Us <i class="fa fa-arrow-right"></i><span></span></a>
            </div>
            <div class="col-lg-5 offset-lg-1">
               <div class="ksr-award__frame">
                  <video class="js-autoplay-video" muted loop playsinline controls preload="metadata"
                     poster="{{ asset('site/images/award/award-poster.jpg') }}" width="576" height="1024"
                     aria-label="The KASAROSE LOGISTICS award certificate being carried from the stage">
                     <source src="{{ asset('site/videos/kasarose-award.mp4') }}" type="video/mp4">
                  </video>
               </div>
            </div>
         </div>
      </div>
   </section>
   <!-- Award Section End -->

@pushOnce('scripts')
   <script src="@siteAsset('js/autoplay-video.js')" defer></script>
@endPushOnce
