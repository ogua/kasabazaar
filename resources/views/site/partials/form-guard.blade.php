{{-- Spam checks for App\Services\EnquirySpamFilter: a field only bots fill in, and when the page was opened. --}}
<div aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden">
   <label>Leave this empty <input type="text" name="{{ \App\Services\EnquirySpamFilter::TRAP_FIELD }}" value="" tabindex="-1" autocomplete="off"></label>
</div>
<input type="hidden" name="{{ \App\Services\EnquirySpamFilter::OPENED_FIELD }}" value="{{ \App\Services\EnquirySpamFilter::openedToken() }}">
