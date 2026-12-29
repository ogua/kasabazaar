@extends('site.layouts.app')

@section('title', 'Contact Us')
@section('meta_description', 'Contact KASAROSE LOGISTICS — phone and email for our US and Ghana teams, and where to find us in both countries.')

@php
$contact = config('website.contact');
$states = array_values(array_diff(array_keys(config('website.service_states', [])), ['Ghana']));
$usMap = filled($contact['address_us'])
    ? 'https://maps.google.com/maps?q='.rawurlencode($contact['address_us']).'&z=15&output=embed'
    : $contact['map_embed_us_region'];
@endphp

@push('styles')
   <link rel="stylesheet" href="@siteAsset('css/contact.css')">
@endpush

@section('content')

   <!-- Contact Hero Start -->
   <section class="ksr-contact">
      <div class="container">
         <div class="ksr-contact__top">
            <div class="ksr-contact__copy">
               <p class="ksr-contact__eyebrow">Contact Us</p>
               <h1 class="ksr-contact__title">We&rsquo;re Here for You</h1>
               <p class="ksr-contact__text">Have a question, need a quote, or want to ship with us? Reach out to the
                  right team below &mdash; we&rsquo;re ready to help.</p>
               <svg class="ksr-contact__swoosh" viewBox="0 0 300 30" aria-hidden="true"><path d="M2 20C60 2 190-4 298 17 190 8 80 10 12 25 3 27-3 23 2 20Z" fill="currentColor"/></svg>
            </div>
            <img class="ksr-contact__office" src="{{ asset('site/images/contact/head-office.jpg') }}" width="810" height="384"
               alt="The KASAROSE LOGISTICS head office at night, flying the company, Ghana and United States flags">
         </div>

         <div class="ksr-contact__cards">
            <article class="ksr-contact-card ksr-contact-card--usa">
               <span class="ksr-contact-card__icon"><i class="fa-solid fa-headset" aria-hidden="true"></i></span>
               <h2>U.S. Support Team</h2>
               <ul>
                  <li><i class="fa-solid fa-phone-volume" aria-hidden="true"></i> Phone: <a href="tel:{{ $contact['phone_us_1_tel'] }}">{{ $contact['phone_us_1'] }}</a></li>
                  <li><i class="fa-solid fa-mobile-screen-button" aria-hidden="true"></i> Alt: <a href="tel:{{ $contact['phone_us_2_tel'] }}">{{ $contact['phone_us_2'] }}</a></li>
                  <li><i class="fa-solid fa-envelope" aria-hidden="true"></i> Email: <a href="mailto:{{ $contact['email_support'] }}">{{ $contact['email_support'] }}</a></li>
               </ul>
               <a href="tel:{{ $contact['phone_us_1_tel'] }}" class="ksr-contact-card__btn">Contact our U.S. Team <i class="fa fa-arrow-right" aria-hidden="true"></i></a>
            </article>

            <article class="ksr-contact-card ksr-contact-card--ghana">
               <span class="ksr-contact-card__icon"><i class="fa-solid fa-phone" aria-hidden="true"></i></span>
               <h2>Ghana Support Team</h2>
               <ul>
                  <li><i class="fa-solid fa-phone-volume" aria-hidden="true"></i> Phone: <a href="tel:{{ $contact['phone_gh_1_tel'] }}">{{ $contact['phone_gh_1'] }}</a></li>
                  <li><i class="fa-solid fa-mobile-screen-button" aria-hidden="true"></i> Alt: <a href="tel:{{ $contact['phone_gh_2_tel'] }}">{{ $contact['phone_gh_2'] }}</a></li>
               </ul>
               <a href="tel:{{ $contact['phone_gh_1_tel'] }}" class="ksr-contact-card__btn ksr-contact-card__btn--solid">Contact our Ghana Team <i class="fa fa-arrow-right" aria-hidden="true"></i></a>
            </article>

            <article class="ksr-contact-card">
               <span class="ksr-contact-card__icon"><i class="fa-solid fa-location-dot" aria-hidden="true"></i></span>
               <h2>Ghana Office</h2>
               <ul>
                  <li>{{ $contact['address_gh'] }}</li>
                  <li>Serving the United States &amp; Ghana</li>
               </ul>
               <a href="#locations" class="ksr-contact-card__btn">Our Locations &amp; Operations <i class="fa fa-arrow-right" aria-hidden="true"></i></a>
            </article>
         </div>
      </div>
   </section>
   <!-- Contact Hero End -->

   <section class="contact-sec sec-padding" id="locations">
      <div class="container">
         <div class="sec-intro">
            <span class="sub-title2 fadeInUp single">Our Locations</span>
            <h2 class="sec-title">Find Us in Ghana and the USA</h2>
         </div>
         <div class="row g-4 mb-5">
            <div class="col-lg-6">
               <div class="ksr-map">
                  <h3 class="display-6">Ghana Office</h3>
                  <p>{{ $contact['address_gh'] }}</p>
                  <iframe src="{!! $contact['map_embed'] !!}" title="Map of our Ghana office in Adako Jachie, Ejisu"
                     allowfullscreen loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
               </div>
            </div>
            <div class="col-lg-6">
               <div class="ksr-map">
                  <h3 class="display-6">USA Warehouse</h3>
                  <p>{{ $contact['address_us'] ?: 'Collecting across '.implode(', ', array_slice($states, 0, -1)).' and '.end($states) }}</p>
                  <iframe src="{{ $usMap }}" title="Map of our USA warehouse"
                     allowfullscreen loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
               </div>
            </div>
         </div>
      </div>
      <div class="container">
         <div class="sec-intro mx-auto text-center">
            <span class="sub-title2 fadeInUp">Get In Touch</span>
            <h2 class="sec-title">Reach Out Anytime for Help</h2>
         </div>
      </div>
      <div class="container-fluid">
         <div class="row contact-form-wrap justify-content-center">
            <div class="col-lg-8">
               <div class="contact-form round"
                  style="background: url({{ asset('site/'.config('website.page_banner')) }}) no-repeat right center / cover;">
                  <div class="form-inner round">
                     <form id="ajax-contact" method="post" action="{{ route('website.enquiries.store') }}">
                        <input type="hidden" name="form_type" value="contact">
                        @include('site.partials.form-guard')
                        @csrf
                        <div class="row">
                           <!-- Full Name -->
                           <div class="form-group col-lg-12">
                              <input type="text" id="name" name="name" class="form-control" placeholder="Your name"
                                 autocomplete="name" required>
                              <i class="fa fa-user"></i>
                           </div>

                           <!-- Email -->
                           <div class="form-group col-lg-6">
                              <input type="email" id="email" name="email" class="form-control" placeholder="Your email"
                                 autocomplete="email" required>
                              <i class="fa fa-envelope"></i>
                           </div>

                           <!-- Phone -->
                           <div class="form-group col-lg-6">
                              <input type="text" id="phone" name="phone" class="form-control" placeholder="Phone no"
                                 autocomplete="tel" required>
                              <i class="fa fa-phone"></i>
                           </div>

                           <!-- Message -->
                           <div class="form-group col-lg-12 top-0">
                              <textarea id="message" name="message" class="form-control" placeholder="Message"
                                 rows="6"></textarea>
                              <i class="fa fa-pen"></i>
                           </div>

                           <div class="col-12 mt-3">
                              @include('site.partials.sms-consent')
                           </div>

                           <div class="col-lg-12">
                              <button type="submit" class="btn btn-primary w-100">Send Message <i
                                    class="fa fa-arrow-right"></i></button>
                           </div>
                           <div class="col-lg-12 mt-3">
                              <div id="form-messages"></div>
                           </div>
                        </div>
                     </form>
                  </div>
               </div>
            </div>
         </div>
      </div>
   </section>

   <section class="pb-5">
      <div class="container">
         @include('site.partials.app-promo', [
             'heading' => 'Prefer your phone?',
             'text' => 'Get the KASAROSE app to follow your shipments and reach our team from anywhere.',
         ])
      </div>
   </section>

@endsection
