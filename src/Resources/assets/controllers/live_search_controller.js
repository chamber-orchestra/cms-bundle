import { Controller } from '@hotwired/stimulus';

// The search field of a list works as the words are typed, without Enter: a moment after the last key (and not for a single letter) the filter form is sent, the list comes back from the
// first page with the pagination of what was found. The page is read again, so the focus is given back to the field, the caret at the end of the words.
// `<label data-controller="live-search"><input data-live-search-target="input" data-action="input->live-search#type" form="cms-filter-form">`
export default class extends Controller {
    static targets = ['input'];

    connect() {
        const key = 'cms-live-search';
        try {
            if (sessionStorage.getItem(key) === window.location.pathname) {
                sessionStorage.removeItem(key);
                const length = this.inputTarget.value.length;
                this.inputTarget.focus();
                this.inputTarget.setSelectionRange(length, length);
            }
        } catch (e) {
            // no storage: the list is filtered all the same, the field just does not get the focus back
        }
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    type() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.send(), 350);
    }

    send() {
        const form = this.inputTarget.form;
        const text = this.inputTarget.value.trim();
        if (!form || (text.length === 1)) return; // one letter would match half of the list: it waits for the next one (an empty field shows the whole list again)
        if (text === (this.inputTarget.defaultValue ?? '').trim()) return; // nothing changed since the page was made
        try {
            sessionStorage.setItem('cms-live-search', window.location.pathname);
        } catch (e) {
            // see connect()
        }
        form.requestSubmit();
    }
}
