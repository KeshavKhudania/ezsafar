<?php
require_once __DIR__ . '/includes/functions.php';

$db = get_db();

// Generate CSRF token if missing
if (empty($_SESSION['contact_csrf_token'])) {
    $_SESSION['contact_csrf_token'] = bin2hex(random_bytes(32));
}

$allowedTypes = ['General', 'Rental Inquiry', 'Used Car Purchase', 'Test Drive', 'Corporate'];
$errors = [];
$formData = [
    'name' => '',
    'phone' => '',
    'email' => '',
    'inquiry_type' => 'General',
    'subject' => '',
    'preferred_date' => '',
    'message' => ''
];

// Handle Secure Form Submission (before any HTML output)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $honeypot  = trim($_POST['website_url'] ?? '');
    $captchaInput = strtoupper(trim($_POST['captcha'] ?? ''));

    // Collect and sanitize inputs
    $formData['name']           = trim($_POST['name'] ?? '');
    $formData['phone']          = trim($_POST['phone'] ?? '');
    $formData['email']          = trim($_POST['email'] ?? '');
    $formData['inquiry_type']   = trim($_POST['inquiry_type'] ?? 'General');
    $formData['subject']        = trim($_POST['subject'] ?? '');
    $formData['preferred_date'] = trim($_POST['preferred_date'] ?? '');
    $formData['message']        = trim($_POST['message'] ?? '');

    // 1. Always consume CAPTCHA on POST to prevent replay attacks
    $sessionCaptcha   = $_SESSION['contact_captcha_code'] ?? '';
    $captchaExpires   = (int)($_SESSION['contact_captcha_expires'] ?? 0);
    unset($_SESSION['contact_captcha_code'], $_SESSION['contact_captcha_expires']);

    // 2. CSRF Validation
    if (empty($csrfToken) || !hash_equals($_SESSION['contact_csrf_token'], $csrfToken)) {
        $errors[] = "Invalid or expired security token. Please refresh the page and try again.";
    }

    // 3. Honeypot Bot Trap
    if ($honeypot !== '') {
        $errors[] = "Automated spam submission detected.";
    }

    // 4. Rate Limiting (max 3 submissions per 10 minutes, min 20s cooldown)
    $now = time();
    $recentSubmissions = array_values(array_filter(
        $_SESSION['contact_submissions'] ?? [],
        fn($ts) => ($now - (int)$ts) < 600
    ));
    $_SESSION['contact_submissions'] = $recentSubmissions;

    if (count($recentSubmissions) >= 3) {
        $errors[] = "Too many queries submitted recently. Please wait a few minutes or call our support desk directly.";
    } elseif (!empty($recentSubmissions) && ($now - end($recentSubmissions)) < 20) {
        $errors[] = "Please wait a few seconds before submitting another query.";
    }

    // 5. CAPTCHA Validation
    if (empty($sessionCaptcha) || $now > $captchaExpires) {
        $errors[] = "CAPTCHA has expired. Please enter the new code shown.";
    } elseif (empty($captchaInput) || !hash_equals($sessionCaptcha, $captchaInput)) {
        $errors[] = "Incorrect CAPTCHA code. Please verify the characters and try again.";
    }

    // 6. Field Validations
    if (mb_strlen($formData['name']) < 2 || mb_strlen($formData['name']) > 100) {
        $errors[] = "Please enter your full name (2 to 100 characters).";
    }

    $phoneDigits = preg_replace('/\D/', '', $formData['phone']);
    if (strlen($phoneDigits) < 10 || strlen($phoneDigits) > 15) {
        $errors[] = "Please enter a valid 10-digit phone or WhatsApp number.";
    }

    if (empty($formData['email']) || !filter_var($formData['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please provide a valid email address so our team can reply.";
    }

    if (!in_array($formData['inquiry_type'], $allowedTypes, true)) {
        $formData['inquiry_type'] = 'General';
    }

    $prefDateDb = null;
    if (!empty($formData['preferred_date'])) {
        $dt = DateTime::createFromFormat('Y-m-d', $formData['preferred_date']);
        if (!$dt || $dt->format('Y-m-d') !== $formData['preferred_date']) {
            $errors[] = "Preferred date format is invalid.";
        } else {
            $prefDateDb = $formData['preferred_date'];
        }
    }

    if (mb_strlen($formData['message']) < 10 || mb_strlen($formData['message']) > 2000) {
        $errors[] = "Please enter a message between 10 and 2000 characters.";
    }

    // 7. Save to Database if valid
    if (empty($errors)) {
        $cleanName    = sanitize($formData['name']);
        $cleanPhone   = sanitize($formData['phone']);
        $cleanEmail   = sanitize($formData['email']);
        $cleanType    = sanitize($formData['inquiry_type']);
        $cleanSubject = sanitize($formData['subject']);
        $cleanMsg     = sanitize($formData['message']);

        $finalMessage = !empty($cleanSubject)
            ? "[Subject: {$cleanSubject}] " . $cleanMsg
            : $cleanMsg;

        $stmt = $db->prepare("
            INSERT INTO inquiries (inquiry_type, car_id, name, phone, email, preferred_date, message, status) 
            VALUES (?, NULL, ?, ?, ?, ?, ?, 'New')
        ");
        $stmt->execute([$cleanType, $cleanName, $cleanPhone, $cleanEmail, $prefDateDb, $finalMessage]);

        // Record submission time & rotate CSRF token
        $_SESSION['contact_submissions'][] = $now;
        $_SESSION['contact_csrf_token'] = bin2hex(random_bytes(32));

        set_flash('success', "Thank you, {$cleanName}! Your query has been received securely. Our Jind support team will contact you shortly.");
        header('Location: ' . BASE_URL . '/contact-us.php?submitted=1');
        exit;
    }
}

// SEO Variables
$pageTitle = "Contact Us | EzSafar Mobility Hub - Jind, Haryana";
$pageDesc = "Have questions about self-drive car rentals, certified used cars, or car valuation in Jind? Reach out to EzSafar support or send a query online.";
$pageKeywords = "contact ezsafar, ezsafar jind phone number, car rental support jind, used cars inquiry haryana";

$contactPhone    = get_setting('contact_phone', PHONE_SUPPORT);
$contactWhatsapp = get_setting('contact_whatsapp', PHONE_WHATSAPP);
$contactEmail    = get_setting('contact_email', EMAIL_SUPPORT);
$hubAddress      = get_setting('primary_hub_address', HUB_LOCATION);
$workingHours    = get_setting('working_hours', '24x7 Roadside Assistance & Hub Desk 08:00 AM - 10:00 PM');
$primaryCity     = get_setting('primary_city', HUB_PRIMARY_CITY);
$primaryState    = get_setting('primary_state', HUB_PRIMARY_STATE);

// Fetch active hubs
$hubs = [];
try {
    $hubs = $db->query("SELECT * FROM hubs WHERE is_active = 1 ORDER BY id ASC")->fetchAll();
} catch (Throwable $e) {
    $hubs = [];
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="max-w-7xl mx-auto px-4 md:px-8 py-10 w-full">
    <!-- Breadcrumb Trail -->
    <nav aria-label="Breadcrumb" class="mb-6 flex items-center gap-2 text-xs text-on-surface-variant">
        <a href="<?= BASE_URL ?>/index.php" class="hover:text-primary flex items-center gap-1">
            <span class="material-symbols-outlined text-sm">home</span>
            <span>Home</span>
        </a>
        <span>/</span>
        <span class="text-on-surface font-bold">Contact Us</span>
    </nav>

    <!-- Header -->
    <div class="pb-8 border-b border-outline-variant/15 flex flex-col md:flex-row md:items-end justify-between gap-4">
        <div>
            <div class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full bg-primary-fixed text-on-primary-fixed text-xs font-bold mb-3">
                <span class="material-symbols-outlined text-sm">support_agent</span> 24x7 CUSTOMER SUPPORT DESK
            </div>
            <h1 class="text-3xl sm:text-5xl font-black text-on-surface tracking-tight">
                Get in Touch with EzSafar
            </h1>
            <p class="text-sm text-on-surface-variant mt-2 max-w-2xl">
                Need help booking a self-drive car, scheduling a 140-point test drive, or inquiring about corporate fleet partnerships in <?= htmlspecialchars($primaryCity) ?>, <?= htmlspecialchars($primaryState) ?>? Send us your query below.
            </p>
        </div>
        <div class="flex items-center gap-2 text-xs font-semibold text-emerald-700 bg-emerald-50 border border-emerald-200 px-3.5 py-2 rounded-xl self-start">
            <span class="material-symbols-outlined text-base">verified_user</span>
            <span>Avg. Response Time: &lt; 30 Mins</span>
        </div>
    </div>

    <!-- Main 2-Column Content -->
    <div class="mt-10 grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">
        <!-- Left Column: Direct Contact Details & Hubs (5 cols) -->
        <div class="lg:col-span-5 space-y-6">
            <!-- Direct Contact Card -->
            <div class="p-6 sm:p-8 rounded-3xl bg-surface-container-lowest border border-outline-variant/15 shadow-sm space-y-5">
                <h2 class="text-xl font-extrabold text-on-surface">Central Mobility Hub</h2>

                <div class="space-y-4 text-sm">
                    <div class="flex items-start gap-3.5 p-3.5 rounded-2xl bg-surface-container-low">
                        <div class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0">
                            <span class="material-symbols-outlined">location_on</span>
                        </div>
                        <div>
                            <div class="text-xs font-bold uppercase text-on-surface-variant">Office &amp; Yard Address</div>
                            <div class="font-semibold text-on-surface mt-0.5"><?= htmlspecialchars($hubAddress) ?></div>
                        </div>
                    </div>

                    <div class="flex items-start gap-3.5 p-3.5 rounded-2xl bg-surface-container-low">
                        <div class="w-10 h-10 rounded-xl bg-primary/10 text-primary flex items-center justify-center shrink-0">
                            <span class="material-symbols-outlined">call</span>
                        </div>
                        <div>
                            <div class="text-xs font-bold uppercase text-on-surface-variant">Phone Support</div>
                            <a href="tel:<?= htmlspecialchars($contactPhone) ?>" class="font-bold text-primary hover:underline text-base block mt-0.5">
                                <?= htmlspecialchars($contactPhone) ?>
                            </a>
                        </div>
                    </div>

                    <div class="flex items-start gap-3.5 p-3.5 rounded-2xl bg-surface-container-low">
                        <div class="w-10 h-10 rounded-xl bg-emerald-500/10 text-emerald-700 flex items-center justify-center shrink-0">
                            <span class="material-symbols-outlined">chat</span>
                        </div>
                        <div>
                            <div class="text-xs font-bold uppercase text-on-surface-variant">WhatsApp Instant Desk</div>
                            <a href="https://wa.me/<?= htmlspecialchars($contactWhatsapp) ?>?text=Hi%20EzSafar,%20I%20have%20a%20query." target="_blank" rel="noopener" class="font-bold text-emerald-700 hover:underline block mt-0.5">
                                Chat on WhatsApp &rarr;
                            </a>
                        </div>
                    </div>

                    <div class="flex items-start gap-3.5 p-3.5 rounded-2xl bg-surface-container-low">
                        <div class="w-10 h-10 rounded-xl bg-secondary-container/10 text-secondary-container flex items-center justify-center shrink-0">
                            <span class="material-symbols-outlined">mail</span>
                        </div>
                        <div>
                            <div class="text-xs font-bold uppercase text-on-surface-variant">Email Support</div>
                            <a href="mailto:<?= htmlspecialchars($contactEmail) ?>" class="font-semibold text-on-surface hover:text-primary block mt-0.5">
                                <?= htmlspecialchars($contactEmail) ?>
                            </a>
                        </div>
                    </div>

                    <div class="flex items-start gap-3.5 p-3.5 rounded-2xl bg-surface-container-low">
                        <div class="w-10 h-10 rounded-xl bg-amber-500/10 text-amber-700 flex items-center justify-center shrink-0">
                            <span class="material-symbols-outlined">schedule</span>
                        </div>
                        <div>
                            <div class="text-xs font-bold uppercase text-on-surface-variant">Working Hours</div>
                            <div class="font-medium text-on-surface text-xs mt-0.5 leading-relaxed"><?= htmlspecialchars($workingHours) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Regional Hubs List -->
            <?php if (!empty($hubs)): ?>
                <div class="p-6 rounded-3xl bg-surface-container-lowest border border-outline-variant/15 shadow-sm space-y-4">
                    <h3 class="text-base font-extrabold text-on-surface flex items-center gap-2">
                        <span class="material-symbols-outlined text-primary">hub</span>
                        <span>Active Regional Pickup Hubs</span>
                    </h3>
                    <div class="space-y-2.5 text-xs">
                        <?php foreach ($hubs as $hub): ?>
                            <div class="p-3 rounded-2xl bg-surface-container-low border border-outline-variant/10 flex items-start justify-between gap-2">
                                <div>
                                    <div class="font-bold text-on-surface"><?= htmlspecialchars($hub['hub_name']) ?></div>
                                    <div class="text-on-surface-variant mt-0.5"><?= htmlspecialchars($hub['address']) ?></div>
                                </div>
                                <span class="px-2 py-0.5 rounded-full bg-primary-fixed text-on-primary-fixed font-bold text-[10px] shrink-0">
                                    <?= htmlspecialchars($hub['city']) ?>
                                </span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Right Column: Secure Query Form with CAPTCHA (7 cols) -->
        <div class="lg:col-span-7">
            <div class="p-6 sm:p-10 rounded-3xl bg-surface-container-lowest border border-outline-variant/15 shadow-lg">
                <div class="flex items-center justify-between gap-3 pb-5 border-b border-outline-variant/15">
                    <div>
                        <h2 class="text-2xl font-black text-on-surface">Send Us a Query</h2>
                        <p class="text-xs text-on-surface-variant mt-1">All inquiries are encrypted and routed directly to our Jind operations team.</p>
                    </div>
                    <span class="hidden sm:inline-flex items-center gap-1 px-3 py-1 rounded-full bg-surface-container text-primary text-[11px] font-bold">
                        <span class="material-symbols-outlined text-sm">lock</span> Protected Form
                    </span>
                </div>

                <?php if (!empty($errors)): ?>
                    <div class="mt-6 p-4 rounded-2xl bg-rose-50 border border-rose-300 text-rose-900 text-xs space-y-1.5">
                        <div class="font-bold flex items-center gap-1.5 text-sm">
                            <span class="material-symbols-outlined text-base">error</span>
                            <span>Please fix the following before submitting:</span>
                        </div>
                        <ul class="list-disc pl-5 space-y-0.5">
                            <?php foreach ($errors as $err): ?>
                                <li><?= htmlspecialchars($err) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form action="<?= BASE_URL ?>/contact-us.php" method="POST" class="mt-6 space-y-5 text-xs" id="contact-query-form">
                    <!-- CSRF Token -->
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['contact_csrf_token']) ?>"/>

                    <!-- Honeypot Field (hidden from humans, bots fill it) -->
                    <div style="position:absolute; left:-9999px; top:-9999px;" aria-hidden="true">
                        <label for="website_url">Leave this field blank</label>
                        <input type="text" name="website_url" id="website_url" tabindex="-1" autocomplete="off" value=""/>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="name" class="block font-bold text-on-surface-variant uppercase mb-1.5">Full Name *</label>
                            <input type="text" name="name" id="name" required maxlength="100" value="<?= htmlspecialchars($formData['name']) ?>" placeholder="e.g. Rajesh Malik" class="w-full px-4 py-3 rounded-xl bg-surface-container-low border border-outline-variant/25 text-sm font-semibold text-on-surface focus:outline-none focus:border-primary focus:bg-white transition-colors"/>
                        </div>
                        <div>
                            <label for="phone" class="block font-bold text-on-surface-variant uppercase mb-1.5">Phone / WhatsApp *</label>
                            <input type="tel" name="phone" id="phone" required maxlength="20" value="<?= htmlspecialchars($formData['phone']) ?>" placeholder="+91 98123 45678" class="w-full px-4 py-3 rounded-xl bg-surface-container-low border border-outline-variant/25 text-sm font-semibold text-on-surface focus:outline-none focus:border-primary focus:bg-white transition-colors"/>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="email" class="block font-bold text-on-surface-variant uppercase mb-1.5">Email Address *</label>
                            <input type="email" name="email" id="email" required maxlength="100" value="<?= htmlspecialchars($formData['email']) ?>" placeholder="you@example.com" class="w-full px-4 py-3 rounded-xl bg-surface-container-low border border-outline-variant/25 text-sm font-semibold text-on-surface focus:outline-none focus:border-primary focus:bg-white transition-colors"/>
                        </div>
                        <div>
                            <label for="inquiry_type" class="block font-bold text-on-surface-variant uppercase mb-1.5">Query Category *</label>
                            <select name="inquiry_type" id="inquiry_type" class="w-full px-4 py-3 rounded-xl bg-surface-container-low border border-outline-variant/25 text-sm font-semibold text-on-surface focus:outline-none focus:border-primary focus:bg-white transition-colors">
                                <option value="General" <?= ($formData['inquiry_type'] === 'General') ? 'selected' : '' ?>>General Inquiry</option>
                                <option value="Rental Inquiry" <?= ($formData['inquiry_type'] === 'Rental Inquiry') ? 'selected' : '' ?>>Self-Drive / Chauffeur Rental</option>
                                <option value="Used Car Purchase" <?= ($formData['inquiry_type'] === 'Used Car Purchase') ? 'selected' : '' ?>>Buying a Certified Used Car</option>
                                <option value="Test Drive" <?= ($formData['inquiry_type'] === 'Test Drive') ? 'selected' : '' ?>>Schedule a Test Drive</option>
                                <option value="Corporate" <?= ($formData['inquiry_type'] === 'Corporate') ? 'selected' : '' ?>>Corporate / Wedding Fleet</option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="subject" class="block font-bold text-on-surface-variant uppercase mb-1.5">Subject (Optional)</label>
                            <input type="text" name="subject" id="subject" maxlength="120" value="<?= htmlspecialchars($formData['subject']) ?>" placeholder="e.g. Weekend Thar rental availability" class="w-full px-4 py-3 rounded-xl bg-surface-container-low border border-outline-variant/25 text-sm font-semibold text-on-surface focus:outline-none focus:border-primary focus:bg-white transition-colors"/>
                        </div>
                        <div>
                            <label for="preferred_date" class="block font-bold text-on-surface-variant uppercase mb-1.5">Preferred Callback / Visit Date</label>
                            <input type="date" name="preferred_date" id="preferred_date" min="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($formData['preferred_date']) ?>" class="w-full px-4 py-3 rounded-xl bg-surface-container-low border border-outline-variant/25 text-sm font-semibold text-on-surface focus:outline-none focus:border-primary focus:bg-white transition-colors"/>
                        </div>
                    </div>

                    <div>
                        <label for="message" class="block font-bold text-on-surface-variant uppercase mb-1.5">Your Message / Query *</label>
                        <textarea name="message" id="message" rows="4" required minlength="10" maxlength="2000" placeholder="Tell us how we can help you (minimum 10 characters)..." class="w-full px-4 py-3 rounded-xl bg-surface-container-low border border-outline-variant/25 text-sm font-medium text-on-surface focus:outline-none focus:border-primary focus:bg-white transition-colors"><?= htmlspecialchars($formData['message']) ?></textarea>
                    </div>

                    <!-- Security CAPTCHA Box -->
                    <div class="p-4 sm:p-5 rounded-2xl bg-surface-container-low border border-outline-variant/20 space-y-3">
                        <div class="flex items-center justify-between">
                            <label for="captcha" class="font-bold text-on-surface uppercase flex items-center gap-1.5">
                                <span class="material-symbols-outlined text-primary text-base">verified_user</span>
                                <span>Security Verification (CAPTCHA) *</span>
                            </label>
                            <span class="text-[11px] text-on-surface-variant">Case-insensitive</span>
                        </div>

                        <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-3">
                            <div class="flex items-center gap-2">
                                <img src="<?= BASE_URL ?>/captcha.php?t=<?= time() ?>" alt="Security CAPTCHA" id="captcha-img" class="rounded-xl border border-outline-variant/30 shadow-sm h-[54px] w-[180px] object-cover bg-white"/>
                                <button type="button" onclick="refreshCaptcha()" class="p-3 rounded-xl bg-white border border-outline-variant/30 hover:bg-surface-container text-primary transition-colors shadow-sm" title="Generate a new CAPTCHA image">
                                    <span class="material-symbols-outlined text-lg">refresh</span>
                                </button>
                            </div>
                            <div class="flex-1">
                                <input type="text" name="captcha" id="captcha" required maxlength="8" autocomplete="off" placeholder="Enter 6-character code" class="w-full px-4 py-3 rounded-xl bg-white border border-outline-variant/30 text-sm font-mono font-bold tracking-widest uppercase text-on-surface focus:outline-none focus:border-primary"/>
                            </div>
                        </div>
                    </div>

                    <button type="submit" class="w-full py-4 rounded-2xl bg-primary hover:bg-primary-container text-white font-bold text-sm shadow-lg shadow-primary/25 transition-all active:scale-95 flex items-center justify-center gap-2">
                        <span class="material-symbols-outlined text-lg">send</span>
                        <span>Submit Secure Query</span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
function refreshCaptcha() {
    const img = document.getElementById('captcha-img');
    img.src = '<?= BASE_URL ?>/captcha.php?t=' + Date.now();
    document.getElementById('captcha').value = '';
    document.getElementById('captcha').focus();
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

