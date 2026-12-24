import { Controller } from '@hotwired/stimulus';

/* Opens the browser print dialog ("PDF olarak kaydet" is offered there). */
export default class extends Controller {
    print(event) {
        event.preventDefault();
        window.print();
    }
}
