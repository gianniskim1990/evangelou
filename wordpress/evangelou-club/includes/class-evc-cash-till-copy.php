<?php
defined('ABSPATH') || (defined('EVC_STANDALONE_TEST') && EVC_STANDALONE_TEST) || exit;

/**
 * STAGE-09: the Greek words of the cash path and of the «next steps» text, in ONE place for the owner's review
 * (the apps have the same words in app/src/club/cashTillCopy.ts; docs/cash-till.md lists them and a test keeps all
 * three in step). Plain constants only: no logic, no WordPress calls. No English words, no emoji.
 */
final class EVC_Cash_Till_Copy {
    /** The payment method title of the cash order in WooCommerce («Μέθοδος πληρωμής»). */
    const PAYMENT_TITLE = 'Μετρητά στο κατάστημα';
    /** Private order notes (never shown to the customer). */
    const NOTE_CREATED = 'Μετρητά στο κατάστημα: η συνδρομή πληρώθηκε στο ταμείο και επιβεβαιώθηκε από το ταμείο (κοινός λογαριασμός ταμείου).';
    const NOTE_CANCELLED = 'Μετρητά στο κατάστημα: η ενεργοποίηση δεν ολοκληρώθηκε και η παραγγελία ακυρώθηκε. Δεν δόθηκε συνδρομή.';

    // ---- the WooCommerce order-received page of a Club order (bank transfer) -------------------------------------
    const THANKYOU_TITLE = 'Τι κάνετε τώρα';
    /** %s = the order number with a hash, e.g. #123 */
    const THANKYOU_STEP_PAY = 'Κάντε κατάθεση 20,00 € στον τραπεζικό λογαριασμό του καταστήματος, με τα στοιχεία που φαίνονται σε αυτή τη σελίδα. Στην αιτιολογία γράψτε τον αριθμό της παραγγελίας: %s.';
    const THANKYOU_STEP_WAIT = 'Η συνδρομή σας ξεκινά όταν το κατάστημα δει την κατάθεση και επιβεβαιώσει την παραγγελία.';
    const THANKYOU_STEP_APP = 'Όταν ξεκινήσει, η κάρτα μέλους με το QR εμφανίζεται στον λογαριασμό σας. Μέχρι τότε η εφαρμογή γράφει ότι δεν υπάρχει ενεργή συνδρομή, και αυτό είναι φυσιολογικό.';
    const THANKYOU_LINK = 'Στον λογαριασμό μέλους';
    /** Shown only while the cash way is on. */
    const THANKYOU_CASH = 'Αν προτιμάτε να πληρώσετε με μετρητά στο κατάστημα, μιλήστε πρώτα με το κατάστημα: αυτή η παραγγελία πρέπει να ακυρωθεί από το κατάστημα πριν γίνει η πληρωμή στο ταμείο.';

    // ---- the owner's list «Μετρητά στο ταμείο» -----------------------------------------------------------------
    const ADMIN_MENU = 'Μετρητά στο ταμείο';
    const ADMIN_TITLE = 'Μετρητά στο ταμείο';
    const ADMIN_LEDE = 'Οι τελευταίες συνδρομές που ενεργοποιήθηκαν από το ταμείο με μετρητά. Συγκρίνετέ τες με τα μετρητά του ταμείου. Η σελίδα είναι μόνο για ανάγνωση.';
    const ADMIN_COL_DATE = 'Ημερομηνία';
    const ADMIN_COL_CUSTOMER = 'Πελάτης';
    const ADMIN_COL_ORDER = 'Παραγγελία';
    const ADMIN_COL_AMOUNT = 'Ποσό';
    const ADMIN_COL_STATUS = 'Κατάσταση παραγγελίας';
    const ADMIN_EMPTY = 'Δεν υπάρχουν ακόμη ενεργοποιήσεις με μετρητά.';
    const ADMIN_REVERSAL = 'Για λάθος εγγραφή: ανοίξτε την παραγγελία και αλλάξτε την κατάσταση σε «Ακυρωμένη» (ή κάντε πλήρη επιστροφή χρημάτων). Η κάρτα του πελάτη παγώνει αμέσως. Από το ταμείο δεν γίνεται αναίρεση. Αν πρέπει να επιστραφούν τα μετρητά, γίνεται με το χέρι.';
    const ADMIN_UNREADABLE = 'Η λίστα δεν μπορεί να διαβαστεί αυτή τη στιγμή.';
    const ADMIN_AUDIT_TITLE = 'Πρόσφατες προσπάθειες από το ταμείο';
    const ADMIN_AUDIT_COL_OUTCOME = 'Αποτέλεσμα';
    const ADMIN_AUDIT_COL_SESSION = 'Συσκευή ταμείου';
    const ADMIN_NEEDS_CHECK = 'Χρειάζεται έλεγχο: η πληρωμή καταγράφηκε αλλά η συνδρομή δεν ξεκίνησε. Ανοίξτε την παραγγελία και ειδοποιήστε τον υπεύθυνο.';
    const ADMIN_NEEDS_CHECK_STALE = 'Χρειάζεται έλεγχο: η παραγγελία έμεινε στη μέση. Ακυρώστε την, ή ολοκληρώστε την ως διαχειριστής αν ο πελάτης πλήρωσε.';
    const OUTCOME_ACTIVATED = 'Ενεργοποιήθηκε';
    const OUTCOME_ALREADY_ACTIVE = 'Είχε ήδη ενεργή συνδρομή';
    const OUTCOME_OPEN_ORDER = 'Υπήρχε ανοιχτή παραγγελία';
    const OUTCOME_NOT_ELIGIBLE = 'Δεν επιτρέπεται';
    const OUTCOME_PENDING = 'Σε εξέλιξη';
    const OUTCOME_MANAGER_REQUIRED = 'Χρειάζεται έλεγχο';
    const OUTCOME_FAILED = 'Δεν ενεργοποιήθηκε';
    const ADMIN_AUDIT_EMPTY = 'Δεν έχουν καταγραφεί προσπάθειες.';

    // ---- till REST messages (the tablet shows its own words; these fill the error envelope) ----------------------
    const MSG_CASH_UNAVAILABLE = 'Η συνδρομή με μετρητά δεν είναι διαθέσιμη αυτή τη στιγμή.';
    const MSG_CASH_QUERY = 'Γράψτε ολόκληρο το e-mail, τουλάχιστον 8 ψηφία του τηλεφώνου ή τουλάχιστον 3 γράμματα του επωνύμου.';
    const MSG_CASH_REFUSED = 'Η συνδρομή δεν μπορεί να ενεργοποιηθεί για αυτόν τον πελάτη.';
}
