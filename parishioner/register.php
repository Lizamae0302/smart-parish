<?php

declare(strict_types=1);



require '../config/db.php';

require '../config/auth.php';



if (($u = current_user()) && ($u['role'] ?? '') === 'parishioner') {

    redirect('dashboard.php');

}



$errors = [];

$firstName = $middleName = $lastName = $email = $contact = $birthday = $gender = '';

$provinceCode = $province = $cityCode = $city = $barangayCode = $barangay = $street = '';



const PRIVACY_NOTICE_VERSION = '2026-10-21';

$privacyAccepted = false;



if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verify_csrf();



    $firstName = normalize_person_name($_POST['first_name'] ?? '');

    $middleName = normalize_person_name($_POST['middle_name'] ?? '');

    $lastName = normalize_person_name($_POST['last_name'] ?? '');

    $email = strtolower(trim($_POST['email'] ?? ''));

    $contact = trim($_POST['contact_number'] ?? '');

    $birthday = trim($_POST['birthday'] ?? '');

    $gender = trim($_POST['gender'] ?? '');
    $genderOther = trim((string)($_POST['gender_other'] ?? ''));

    $provinceCode = trim($_POST['province_code'] ?? '');

    $province = trim($_POST['province'] ?? '');

    $cityCode = trim($_POST['city_municipality_code'] ?? '');

    $city = trim($_POST['city_municipality'] ?? '');

    $barangayCode = trim($_POST['barangay_code'] ?? '');

    $barangay = trim($_POST['barangay'] ?? '');

    $street = trim($_POST['street_purok'] ?? '');

    $password = $_POST['password'] ?? '';

    $confirm = $_POST['confirm_password'] ?? '';

    $privacyAccepted = isset($_POST['privacy_consent']) && $_POST['privacy_consent'] === '1';



    if (mb_strlen($firstName) < 2 || !preg_match("/^[\p{L}\p{M} .'-]+$/u", $firstName)) $errors[] = 'First name must have at least 2 characters and contain letters only.';

    if (mb_strlen($lastName) < 2 || !preg_match("/^[\p{L}\p{M} .'-]+$/u", $lastName)) $errors[] = 'Last name must have at least 2 characters and contain letters only.';
    if ($middleName !== '' && !preg_match("/^[\p{L}\p{M} .'-]+$/u", $middleName)) $errors[] = 'Middle name may contain letters, spaces, hyphens, and apostrophes only.';



    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $errors[] = 'Enter a valid email address.';

    } elseif (!preg_match('/^[A-Z0-9._%+-]+@(gmail\.com|yahoo\.com|outlook\.com)$/i', $email)) {

        $errors[] = 'Email must use @gmail.com, @yahoo.com, or @outlook.com.';

    }



    if (!preg_match('/^09\d{9}$/', $contact)) {

        $errors[] = 'Contact number must be exactly 11 digits and start with 09.';

    }



    if (!$provinceCode || !$province) $errors[] = 'Select your province.';

    if (!$cityCode || !$city) $errors[] = 'Select your city or municipality.';

    if (!$barangayCode || !$barangay) $errors[] = 'Select your barangay.';

    if ($street === '') $errors[] = 'Enter your purok, street, or house address.';



    if (!$birthday) {

        $errors[] = 'Please enter your birthday.';

    } else {

        $birthDate = DateTime::createFromFormat('Y-m-d', $birthday);

        $today = new DateTime('today');



        if (!$birthDate || $birthDate->format('Y-m-d') !== $birthday || $birthDate > $today) {

            $errors[] = 'Please enter a valid birthday.';

        } elseif ($birthDate->diff($today)->y < 18) {

            $errors[] = 'You must be at least 18 years old to create an account.';

        }

    }



    if (!in_array($gender, ['Male', 'Female', 'Other'], true)) {
        $errors[] = 'Select your gender.';
    } elseif ($gender === 'Other') {
        if ($genderOther === '') {
            $errors[] = 'Please specify your gender.';
        } elseif (mb_strlen($genderOther) < 2 || mb_strlen($genderOther) > 30 || !preg_match("/^[\p{L}\p{M} .'-]+$/u", $genderOther)) {
            $errors[] = 'Specify your gender using 2–30 letters (spaces, hyphens and apostrophes allowed).';
        } else {
            $gender = $genderOther;
        }
    }

    if (strlen($password) < 8) $errors[] = 'Password must be at least 8 characters.';

    if (!preg_match('/[A-Z]/', $password)) $errors[] = 'Password must contain at least one uppercase letter.';

    if (!preg_match('/[^A-Za-z0-9]/', $password)) $errors[] = 'Password must contain at least one special character.';

    // Reject a short list of easily guessed passwords; do not compare against other users' hashes.
    $commonPasswords = ['Password123!', 'Password@123', 'Admin123!', 'Welcome123!', 'Qwerty123!', '12345678A!', 'Password1!', 'Parish123!'];
    if (in_array(strtolower($password), array_map('strtolower', $commonPasswords), true)) {
        $errors[] = 'This password is too common. Choose a more unique password.';
    }

    if ($password !== $confirm) $errors[] = 'Passwords do not match.';

    if (!$privacyAccepted) $errors[] = 'You must agree to the Data Privacy Notice before creating an account.';



    if (!$errors) {

        $s = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');

        $s->execute([$email]);



        if ($s->fetch()) {

            $errors[] = 'This email address is already registered. Please use another email or log in.';

        } else {

            try {

                $fullName = trim(implode(' ', array_filter([$firstName, $middleName, $lastName])));

                $address = implode(', ', array_filter([$street, $barangay, $city, $province]));

                $hash = password_hash($password, PASSWORD_DEFAULT);



                $s = $pdo->prepare(

                    "INSERT INTO users (

                        first_name, middle_name, last_name, full_name, email,

                        contact_number, province_code, province,

                        city_municipality_code, city_municipality,

                        barangay_code, barangay, street_purok, address,

                        birthday, gender, password, role, status,

                        privacy_consent_at, privacy_notice_version

                    ) VALUES (

                        ?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,

                        'parishioner','active',NOW(),?

                    )"

                );



                $s->execute([

                    $firstName, $middleName ?: null, $lastName, $fullName, $email,

                    $contact, $provinceCode, $province, $cityCode, $city,

                    $barangayCode, $barangay, $street, $address, $birthday,

                    $gender, $hash, PRIVACY_NOTICE_VERSION

                ]);



                $id = (int)$pdo->lastInsertId();



                log_activity(

                    $pdo,

                    $id,

                    'Parishioner registered and accepted Data Privacy Consent'

                );



                $_SESSION['registration_success'] =

                    'You have successfully created an account. You may now log in.';



                redirect('login.php');

                exit;

            } catch (PDOException $e) {

                if ($e->getCode() === '23000') {

                    $errors[] = 'This email address is already registered. Please use another email or log in.';

                } else {

                    error_log($e->getMessage());

                    $errors[] = 'Registration failed. Please try again.';

                }

            }

        }

    }

}

?>

<!doctype html>

<html lang="en">

<head>

<meta charset="utf-8">

<meta name="viewport" content="width=device-width,initial-scale=1">

<title>Create Account · Smart Parish</title>

<link rel="preconnect" href="https\://fonts.googleapis.com">

<link rel="preconnect" href="https\://fonts.gstatic.com" crossorigin>

<link href="https\://fonts.googleapis.com/css2?family=EB+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400&family=Playfair+Display:ital,wght@0,500;0,600;0,700;1,500&display=swap" rel="stylesheet">

<link rel="stylesheet" href="../assets/css/style.css">

<link rel="stylesheet" href="../assets/css/auth.css">

<style>

*{box-sizing:border-box}html,body{max-width:100%;overflow-x:hidden}

.privacy-modal{position:fixed;inset:0;z-index:99999;display:flex;align-items:center;justify-content:center;padding:20px;background:rgba(255,254,250,.82);-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px)}

.privacy-modal.is-hidden{display:none}

.privacy-dialog{width:min(640px,100%);max-height:calc(100dvh - 40px);overflow-y:auto;background:#FFFEFA;border:1px solid #E7CF82;border-radius:22px;padding:30px;box-shadow:0 24px 70px rgba(59,42,31,.20)}

.privacy-icon{width:54px;height:54px;display:flex;align-items:center;justify-content:center;margin-bottom:16px;border-radius:50%;background:#FAF3D7;border:1px solid #DFC56F;font-size:24px}

.privacy-eyebrow{margin-bottom:6px;color:#95701F;font-size:12px;font-weight:700;letter-spacing:.12em;text-transform:uppercase}

.privacy-dialog h2{margin:0 0 12px;color:#3B2A1F;font-family:"Playfair Display",serif;font-size:clamp(24px,4vw,32px)}

.privacy-dialog p,.privacy-dialog li{color:#5A4030;font-size:14px;line-height:1.65}.privacy-dialog ul{padding-left:22px}

.privacy-confirmation{margin-top:18px;padding:16px;background:#FFF9ED;border:1px solid #E7CF82;border-radius:14px;color:#3B2A1F;line-height:1.6;font-size:14px}

.privacy-actions{display:flex;justify-content:flex-end;align-items:center;gap:10px;margin-top:22px}

.privacy-cancel,.privacy-agree{min-height:44px;padding:11px 20px;border-radius:10px;font:inherit;font-weight:700;cursor:pointer}

.privacy-cancel{border:1px solid #D4AF37;background:transparent;color:#755719}.privacy-cancel:hover{background:#FAF3D7}

.privacy-agree{border:0;background:#D4AF37;color:#3B2A1F}.privacy-agree:hover{filter:brightness(.96)}

.privacy-check{display:flex;align-items:flex-start;gap:10px;color:#5A4030;font-size:14px;line-height:1.5;cursor:pointer}

.privacy-check input[type=checkbox]{flex:0 0 auto;width:18px;height:18px;margin-top:2px;cursor:pointer}.privacy-check a{color:#755719}

button.btn:disabled{opacity:.5;cursor:not-allowed}
.gender-other-wrap{display:block;margin-top:12px}.gender-other-wrap[hidden]{display:none!important}.gender-other-wrap span{display:block;margin-bottom:7px}.gender-other-wrap input{width:100%}
.field .validation-note{display:block;margin-top:6px;font-size:12px;line-height:1.4;color:#A34E45}.field .validation-note.ok{color:#52734D}.field input.field-invalid,.field select.field-invalid{border-color:#C98278!important;box-shadow:0 0 0 2px rgba(163,78,69,.08)!important}.field input.field-valid,.field select.field-valid{border-color:#7FA078!important}

.password-feedback{margin-top:8px;min-height:20px;font-size:12px;line-height:1.45}

.password-requirements{display:flex;flex-wrap:wrap;gap:6px 12px;margin-top:7px}

.password-rule{display:inline-flex;align-items:center;gap:5px;color:#8A7768;transition:color .18s ease}

.password-rule::before{content:"○";width:15px;text-align:center;font-family:Arial,sans-serif;font-weight:700}

.password-rule.is-valid{color:#52734D}.password-rule.is-valid::before{content:"✓";color:#52734D}

.password-field-status{display:flex;align-items:center;gap:6px;color:#8A7768;font-weight:600}

.password-field-status::before{content:"";width:7px;height:7px;flex:0 0 7px;border-radius:50%;background:#B8AA9E}

.password-field-status.is-valid{color:#52734D}.password-field-status.is-valid::before{background:#52734D}

.password-field-status.is-invalid{color:#A34E45}.password-field-status.is-invalid::before{background:#A34E45}

.password-input-valid{border-color:#7FA078!important;box-shadow:0 0 0 3px rgba(82,115,77,.08)!important}

.password-input-invalid{border-color:#C98278!important;box-shadow:0 0 0 3px rgba(163,78,69,.07)!important}

@media(max-width:768px){

.auth-shell{width:100%;max-width:100%;min-height:100dvh}.auth-panel{width:100%;max-width:100%;min-width:0;padding-left:20px;padding-right:20px}

.form-grid{width:100%;max-width:100%;grid-template-columns:1fr!important}

.form-section,.form-section.full,.field,.field.full{grid-column:1/-1!important;width:100%;max-width:100%;min-width:0}

.address-fields{width:100%;grid-template-columns:1fr!important}.field input,.field select,.field textarea{width:100%;max-width:100%;font-size:16px}

.password-requirements{display:grid;grid-template-columns:1fr;gap:4px}.privacy-check,.privacy-check span{width:100%;min-width:0}

.btn,button.btn{width:100%;max-width:100%;min-height:48px}.privacy-modal{padding:14px}.privacy-dialog{width:100%;max-width:100%;max-height:calc(100dvh - 28px);padding:22px 18px}

.privacy-actions{flex-direction:column-reverse;align-items:stretch}.privacy-cancel,.privacy-agree{width:100%}}

@media(max-width:480px){.auth-panel{padding-left:16px;padding-right:16px}.auth-head h1{font-size:clamp(29px,9vw,38px)}.auth-head .muted{font-size:14px;line-height:1.6}.privacy-modal{padding:10px}.privacy-dialog{padding:20px 16px;border-radius:16px}.auth-switch{text-align:center}}

</style>

</head>

<body class="login-page lp-auth">



<div class="privacy-modal is-hidden" id="privacyModal" role="dialog" aria-modal="true" aria-labelledby="privacyTitle">

<div class="privacy-dialog">

<div class="privacy-icon" aria-hidden="true">🔒</div>

<div class="privacy-eyebrow">Smart Parish</div>

<h2 id="privacyTitle">Data Privacy Notice</h2>

<p>Before creating your Smart Parish account, please read how the personal information you provide will be collected, processed, stored, and used.</p>

<p>By creating an account, you acknowledge that Smart Parish and authorized Parish Office personnel may process the information you provide for legitimate parish-related purposes, including:</p>

<ul>

<li>creating and maintaining your Smart Parish account;</li>

<li>booking and managing parish services and appointments;</li>

<li>processing certificate, document, and permit requests;</li>

<li>verifying information submitted through the system;</li>

<li>managing schedules and service availability;</li>

<li>sending important notifications and service updates;</li>

<li>communication between you and authorized Parish Office personnel;</li>

<li>maintaining records related to parish services you request.</li>

</ul>

<p>Information may be exchanged between you and authorized Parish Office personnel when necessary for verification, scheduling, processing requests, responding to concerns, and providing the parish services you request.</p>

<p>Smart Parish will handle the personal information you provide responsibly and use it only for legitimate parish and system purposes, subject to applicable data privacy requirements.</p>

<div class="privacy-confirmation"><strong>By selecting “I Agree,” I confirm that I have read and understood this notice and voluntarily consent to the processing of the personal information I provide through Smart Parish.</strong></div>

<div class="privacy-actions">

<button type="button" class="privacy-cancel" id="privacyCancel">Close</button>

<button type="button" class="privacy-agree" id="privacyAgree">I Agree</button>

</div>

</div>

</div>



<main class="auth-shell">

<aside class="auth-art" aria-hidden="true">

<a class="auth-brand" href="../index.php"><span class="lp-emblem" aria-hidden="true"></span><span>Smart Parish</span></a>

<div class="auth-halo"><i class="gold"></i><i class="wood"></i></div>

<div class="auth-art-copy"><blockquote>“Whatever you do, work at it with all your heart, as working for the Lord.”</blockquote><cite>Colossians 3:23</cite></div>

</aside>



<section class="auth-panel">

<a class="auth-brand auth-brand-mobile" href="../index.php"><span class="lp-emblem" aria-hidden="true"></span><span>Smart Parish</span></a>

<header class="auth-head">

<div class="eyebrow">Parishioner Registration</div>

<h1>Create your account</h1>

<p class="muted">Register once to book and track parish services.</p>

</header>



<?php if ($errors): ?>

<div class="notice error" role="alert">

<?php foreach ($errors as $x): ?><div>• <?= e($x) ?></div><?php endforeach; ?>

</div>

<?php endif; ?>



<form method="post" class="form-grid" id="registrationForm" novalidate>

<?= csrf_field() ?>



<div class="form-section full"><span>Personal details</span></div>



<label class="field"><span>First Name</span><input name="first_name" value="<?= e($firstName) ?>" required maxlength="80" autocomplete="given-name" placeholder="First Name"></label>

<label class="field"><span>Middle Name <small class="muted">(optional)</small></span><input name="middle_name" value="<?= e($middleName) ?>" maxlength="80" autocomplete="additional-name" placeholder="Middle Name"></label>

<label class="field full"><span>Last Name</span><input name="last_name" value="<?= e($lastName) ?>" required maxlength="80" autocomplete="family-name" placeholder="Last Name"></label>



<label class="field"><span>Birthday</span><input type="date" name="birthday" value="<?= e($birthday) ?>" max="<?= date('Y-m-d', strtotime('-18 years')) ?>" required></label>

<div class="field">
    <label for="genderSelect"><span>Gender</span></label>
    <select id="genderSelect" name="gender" required>
        <option value="">Select gender</option>
        <?php foreach (['Male', 'Female', 'Other'] as $g): ?>
        <option value="<?= e($g) ?>" <?= ($gender === $g || ($g === 'Other' && $gender !== '' && !in_array($gender, ['Male', 'Female'], true))) ? 'selected' : '' ?>><?= e($g) ?></option>
        <?php endforeach; ?>
    </select>
    <label for="genderOther" id="genderOtherWrap" class="gender-other-wrap" <?= ($gender === 'Other' || ($gender !== '' && !in_array($gender, ['Male', 'Female'], true))) ? '' : 'hidden' ?>>
        <span>Please specify your gender</span>
        <input type="text" id="genderOther" name="gender_other" maxlength="30" placeholder="Enter your gender" value="<?= e($genderOther ?? ($gender !== 'Other' && !in_array($gender, ['Male', 'Female'], true) ? $gender : '')) ?>">
    </label>
</div>



<div class="form-section full"><span>Contact</span></div>

<label class="field"><span>Email Address</span><input type="email" name="email" value="<?= e($email) ?>" required autocomplete="email" pattern="[A-Za-z0-9._%+\-]+@(gmail\.com|yahoo\.com|outlook\.com)" title="Use a Gmail, Yahoo, or Outlook email address" placeholder="name@gmail.com"></label>

<label class="field"><span>Contact Number</span><input type="tel" name="contact_number" value="<?= e($contact) ?>" required inputmode="numeric" minlength="11" maxlength="11" pattern="09[0-9]{9}" title="Enter exactly 11 digits starting with 09" placeholder="09XXXXXXXXX" oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,11)"></label>



<div class="form-section full"><span>Address</span></div>

<div class="field full">

<div class="address-fields" data-address-selector data-province-code="<?= e($provinceCode) ?>" data-city-code="<?= e($cityCode) ?>" data-barangay-code="<?= e($barangayCode) ?>">

<label class="field"><span>Province</span><select name="province_code" data-province required disabled><option value="">Loading provinces…</option></select></label>

<label class="field"><span>City / Municipality</span><select name="city_municipality_code" data-city required disabled><option value="">Select province first</option></select></label>

<label class="field"><span>Barangay</span><select name="barangay_code" data-barangay required disabled><option value="">Select city first</option></select></label>

<label class="field"><span>Purok / Street / House No.</span><input name="street_purok" value="<?= e($street) ?>" required placeholder="e.g. Purok 3, M.L. Quezon St."></label>

<input type="hidden" name="province" value="<?= e($province) ?>" data-province-name>

<input type="hidden" name="city_municipality" value="<?= e($city) ?>" data-city-name>

<input type="hidden" name="barangay" value="<?= e($barangay) ?>" data-barangay-name>

<div class="address-help" data-address-status></div>

</div>

</div>



<div class="form-section full"><span>Security</span></div>

<label class="field">

<span>Password</span>

<input type="password" name="password" id="password" minlength="8" pattern="(?=.*[A-Z])(?=.*[^A-Za-z0-9]).{8,}" title="At least 8 characters with 1 uppercase letter and 1 special character" required autocomplete="new-password" placeholder="8+ chars, uppercase & special">

<div class="password-feedback" aria-live="polite"><div class="password-requirements">

<span class="password-rule" data-password-rule="length">8+ characters</span>

<span class="password-rule" data-password-rule="uppercase">1 uppercase</span>

<span class="password-rule" data-password-rule="special">1 special character</span>

</div></div>

</label>



<label class="field">

<span>Confirm Password</span>

<input type="password" name="confirm_password" id="confirmPassword" minlength="8" required autocomplete="new-password" placeholder="Repeat password">

<div class="password-feedback" aria-live="polite"><span class="password-field-status" id="confirmPasswordStatus">Re-enter your password to confirm it.</span></div>

</label>



<div class="field full">

<label class="privacy-check">

<input type="checkbox" name="privacy_consent" id="privacyConsent" value="1" required <?= $privacyAccepted ? 'checked' : '' ?>>

<span>I have read and agree to the <a href="#" id="openPrivacy"><b>Data Privacy Notice</b></a> and consent to the processing of my personal information.</span>

</label>

</div>



<button class="btn field full" type="submit" id="createBtn" disabled>Create account</button>

</form>



<p class="auth-switch muted">Already have an account? <a href="login.php"><b>Log in</b></a></p>

</section>

</main>



<script src="../assets/js/address-selector.js"></script>

<script src="../assets/js/password-eye.js?v=20261010-single-eye-fix3"></script>

<script>
(function(){
  const select=document.getElementById('genderSelect');
  const wrap=document.getElementById('genderOtherWrap');
  const input=document.getElementById('genderOther');
  if(!select||!wrap||!input)return;
  function update(){const other=select.value==='Other';wrap.hidden=!other;input.required=other;input.disabled=!other;if(!other)input.value='';}
  select.addEventListener('change',update);
  update();
})();

(function(){

const password=document.getElementById('password'),confirmPassword=document.getElementById('confirmPassword'),confirmStatus=document.getElementById('confirmPasswordStatus');

if(!password||!confirmPassword||!confirmStatus)return;

const rules={length:document.querySelector('[data-password-rule="length"]'),uppercase:document.querySelector('[data-password-rule="uppercase"]'),special:document.querySelector('[data-password-rule="special"]')};

function state(v){return{length:v.length>=8,uppercase:/[A-Z]/.test(v),special:/[^A-Za-z0-9]/.test(v)}}

function paint(el,status){el.classList.remove('password-input-valid','password-input-invalid');if(status==='valid')el.classList.add('password-input-valid');if(status==='invalid')el.classList.add('password-input-invalid')}

function updateConfirm(){const v=confirmPassword.value;confirmStatus.classList.remove('is-valid','is-invalid');if(v===''){confirmStatus.textContent='Re-enter your password to confirm it.';paint(confirmPassword,'');return}if(password.value!==''&&v===password.value){confirmStatus.textContent='Passwords match.';confirmStatus.classList.add('is-valid');paint(confirmPassword,'valid')}else{confirmStatus.textContent='Passwords do not match.';confirmStatus.classList.add('is-invalid');paint(confirmPassword,'invalid')}}

function updatePassword(){const st=state(password.value);Object.keys(st).forEach(k=>{if(rules[k])rules[k].classList.toggle('is-valid',st[k])});const ok=st.length&&st.uppercase&&st.special;paint(password,password.value===''?'':(ok?'valid':'invalid'));updateConfirm()}

password.addEventListener('input',updatePassword);confirmPassword.addEventListener('input',updateConfirm);updatePassword();

})();



(function(){

const modal=document.getElementById('privacyModal'),openLink=document.getElementById('openPrivacy'),agreeBtn=document.getElementById('privacyAgree'),closeBtn=document.getElementById('privacyCancel'),check=document.getElementById('privacyConsent'),createBtn=document.getElementById('createBtn');

if(!modal||!openLink||!agreeBtn||!closeBtn||!check||!createBtn)return;

function syncButton(){createBtn.disabled=!check.checked}

function openModal(){modal.classList.remove('is-hidden');document.body.style.overflow='hidden'}

function closeModal(){modal.classList.add('is-hidden');document.body.style.overflow=''}

check.addEventListener('change',syncButton);syncButton();

openLink.addEventListener('click',e=>{e.preventDefault();openModal()});

agreeBtn.addEventListener('click',()=>{check.checked=true;syncButton();closeModal()});

closeBtn.addEventListener('click',closeModal);

modal.addEventListener('click',e=>{if(e.target===modal)closeModal()});

document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!modal.classList.contains('is-hidden'))closeModal()});

})();

(function(){
  const form=document.getElementById('registrationForm');
  if(!form)return;
  const fields=[...form.querySelectorAll('input:not([type="hidden"]):not([type="checkbox"]), select')];
  const touched=new WeakSet();
  const labels={first_name:'First name',middle_name:'Middle name',last_name:'Last name',birthday:'Birthday',gender:'Gender',gender_other:'Gender description',email:'Email address',contact_number:'Contact number',province_code:'Province',city_municipality_code:'City / Municipality',barangay_code:'Barangay',street_purok:'Address',password:'Password',confirm_password:'Confirm password'};
  const namePattern=/^[\p{L}\p{M} .'-]+$/u;
  const genderPattern=/^[\p{L}\p{M} .'-]+$/u;
  function reason(field){
    if(field.disabled || (field.name==='gender_other' && form.elements.gender.value!=='Other'))return '';
    const value=field.value.trim();
    const label=labels[field.name]||'This field';
    if(field.required&&!value)return `${label} is required.`;
    if(!value)return '';
    switch(field.name){
      case 'first_name':case 'last_name':
        return value.length<2||!namePattern.test(value)?`${label} must contain at least 2 characters and letters only.`:'';
      case 'middle_name':return !namePattern.test(value)?'Use letters, spaces, hyphens or apostrophes only.':'';
      case 'gender_other':return value.length<2||value.length>30||!genderPattern.test(value)?'Enter 2–30 letters; spaces, hyphens and apostrophes are allowed.':'';
      case 'birthday':{
        const date=new Date(value+'T12:00:00');
        const limit=new Date();limit.setHours(0,0,0,0);limit.setFullYear(limit.getFullYear()-18);
        return Number.isNaN(date.getTime())||date>limit?'You must enter a valid birthday and be at least 18 years old.':'';
      }
      case 'email':return !/^[A-Z0-9._%+-]+@(gmail\.com|yahoo\.com|outlook\.com)$/i.test(value)?'Use a valid Gmail, Yahoo, or Outlook email address.':'';
      case 'contact_number':return !/^09\d{9}$/.test(value)?'Enter exactly 11 digits starting with 09.':'';
      case 'password':{
        if(value.length<8||!/[A-Z]/.test(value)||!/[^A-Za-z0-9]/.test(value))return 'Use 8+ characters, an uppercase letter and a special character.';
        const common=['password123!','password@123','admin123!','welcome123!','qwerty123!','12345678a!','password1!','parish123!'];
        return common.includes(value.toLowerCase())?'This password is too common. Choose a more unique password.':'';
      }
      case 'confirm_password':return value!==form.elements.password.value?'Passwords do not match.':'';
      default:return !field.checkValidity()?`Please enter a valid ${label.toLowerCase()}.`:'';
    }
  }
  function paint(field,show){
    const error=reason(field);
    let note=field.parentElement.querySelector(':scope > .validation-note');
    if(!note){note=document.createElement('small');note.className='validation-note';note.setAttribute('aria-live','polite');field.insertAdjacentElement('afterend',note);}
    note.textContent=show?error:'';
    field.classList.toggle('field-invalid',Boolean(show&&error));
    field.classList.toggle('field-valid',Boolean(show&&!error&&field.value.trim()));
    field.setAttribute('aria-invalid',String(Boolean(show&&error)));
    return !error;
  }
  fields.forEach(field=>{
    const refresh=()=>{touched.add(field);paint(field,true);if(field.name==='password')paint(form.elements.confirm_password,touched.has(form.elements.confirm_password));};
    field.addEventListener('input',refresh);
    field.addEventListener('change',refresh);
    field.addEventListener('blur',refresh);
  });
  form.elements.gender.addEventListener('change',()=>paint(form.elements.gender_other,false));
  form.addEventListener('submit',event=>{
    let first=null;
    fields.forEach(field=>{if(!paint(field,true)&&!first)first=field;});
    const consent=form.elements.privacy_consent;
    let consentNote=document.getElementById('privacyValidationNote');
    if(!consentNote){consentNote=document.createElement('small');consentNote.id='privacyValidationNote';consentNote.className='validation-note';consent.parentElement.appendChild(consentNote);}
    consentNote.textContent=consent.checked?'':'Please agree to the Data Privacy Notice to register.';
    if(!consent.checked&&!first)first=consent;
    if(first){event.preventDefault();first.focus();first.scrollIntoView({behavior:'smooth',block:'center'});}
  });
})();

</script>

</body>

</html>
