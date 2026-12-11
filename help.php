<?php
/* Help (GIGW 3.0 5.1.14; DBIM v3 5.6; checklist 4 "Help"): accessibility features, screen reader access,
   text size, opening PDF files, languages, frequently asked questions and image credits (moved here from
   credits.html, which stays in place). Linked from the footer on every page. */
require_once __DIR__ . '/partials/i18n.php';   /* English / Hindi (lang/hi.php "help.*"; the Hindi body is below) */
$hi = i18n_lang() === 'hi';
$pageTitle    = t('help.page_title', 'Help | SJVN ERP Portal');
$pageDesc     = t('help.page_desc', 'Help for the SJVN ERP Portal: accessibility features, screen reader access, text size, opening PDF manuals, languages and image credits.');
$pageKeywords = 'SJVN ERP help, screen reader access, accessibility, text size, PDF, Adobe Acrobat Reader, NVDA, JAWS, VoiceOver, TalkBack, image credits';
$pageKey      = 'help';
$pageUpdated  = '2026-12-10';
include 'partials/head.php';
$gpRaw = static fn(string $k, string $f): string => function_exists('t') ? (string) t($k, $f) : $f;
$gpT   = static fn(string $k, string $f): string => htmlspecialchars($gpRaw($k, $f), ENT_QUOTES, 'UTF-8');
$gpNew = '<span class="sr-only"' . ($hi ? ' lang="hi"' : '') . '> ' . $gpT('footer.new_window', '(opens in a new window)') . '</span>';
$gpExt = '<svg class="gp-ext" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/></svg>';
$gpSections = [
    'accessibility' => $gpRaw('help.toc.accessibility', 'Accessibility features'),
    'screen-reader' => $gpRaw('help.toc.screen_reader', 'Screen reader access'),
    'text-size'     => $gpRaw('help.toc.text_size', 'Changing the text size'),
    'pdf'           => $gpRaw('help.toc.pdf', 'Opening PDF files'),
    'languages'     => $gpRaw('help.toc.languages', 'Languages'),
    'faq'           => $gpRaw('help.toc.faq', 'Frequently asked questions'),
    'credits'       => $gpRaw('help.toc.credits', 'Image credits'),
];
?>
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [[$gpRaw('help.title', 'Help')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h"><?= $gpT('help.title', 'Help') ?></h1>
      <p class="gp-lead"><?= $gpT('help.lead', 'How to use the SJVN ERP Portal with a keyboard, a screen reader or larger text, how to open the user manuals, and who to ask when something does not work.') ?></p>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $gpT('help.title', 'Help') ?>">
    <div class="wrap grid gp-layout">
      <nav class="gp-toc" aria-labelledby="toc-h">
        <p class="gp-toc__h" id="toc-h"><?= $gpT('page.toc', 'On this page') ?></p>
        <ul>
          <?php foreach ($gpSections as $id => $label): ?>
          <li><a href="#<?= $id ?>"><?= htmlspecialchars($label) ?></a></li>
          <?php endforeach; ?>
        </ul>
      </nav>

      <div class="gp-main">
        <?php if ($hi): /* Hindi version of the help text (standard Government of India Hindi; terms: docs/glossary-hi.md) */ ?>
        <section class="gp-sec" id="accessibility" aria-labelledby="accessibility-h">
          <h2 id="accessibility-h"><?= htmlspecialchars($gpSections['accessibility']) ?></h2>
          <p>एसजेवीएन ईआरपी पोर्टल भारत सरकार की वेबसाइटों और ऐप्स के लिए दिशानिर्देश (<span lang="en">GIGW 3.0</span>) का पालन करता है और वेब सामग्री सुगम्यता दिशानिर्देश (<span lang="en">WCAG</span>) 2.1 के स्तर एए के अनुरूप होने का लक्ष्य रखता है, ताकि सहायक प्रौद्योगिकियों, केवल कीबोर्ड या छोटी स्क्रीन का उपयोग करने वाले व्यक्ति भी इसका उपयोग कर सकें।</p>
          <ul>
            <li><strong>मुख्य सामग्री पर जाएँ:</strong> हर पृष्ठ का पहला लिंक। पृष्ठ खुलने के बाद एक बार <kbd lang="en">Tab</kbd> दबाएँ, फिर <kbd lang="en">Enter</kbd> दबाएँ, ताकि हेडर को छोड़कर सीधे सामग्री पर पहुँच सकें।</li>
            <li><strong>सुगम्यता नियंत्रण:</strong> हर पृष्ठ के ऊपर दाईं ओर व्यक्ति वाला आइकन (फ़ोन पर मेनू में ‘सुगम्यता नियंत्रण’ बटन) एक पैनल खोलता है, जिसमें पाठ का आकार बदलने, डार्क कंट्रास्ट, रंग उलटने, संतृप्ति कम करने, लिंक हाइलाइट करने, चित्र छिपाने और कर्सर बड़ा करने के विकल्प हैं। आपके चुने हुए विकल्प आपके उपकरण पर सहेजे जाते हैं।</li>
            <li><strong>कीबोर्ड:</strong> <kbd lang="en">Tab</kbd> और <kbd lang="en">Shift</kbd> + <kbd lang="en">Tab</kbd> से लिंक, बटन और फ़ील्ड के बीच जाएँ; <kbd lang="en">Enter</kbd> से लिंक खोलें; <kbd lang="en">Space</kbd> से बटन दबाएँ; <kbd lang="en">Esc</kbd> से मेनू या डायलॉग बंद करें। उपयोगकर्ता पुस्तिका लाइब्रेरी में <kbd lang="en">/</kbd> दबाने पर खोज बॉक्स पर पहुँचते हैं।</li>
            <li><strong>संरचना:</strong> हर पृष्ठ में एक मुख्य शीर्षक, क्रम से शीर्षक, ब्रेडक्रम्ब और नामित क्षेत्र हैं, ताकि स्क्रीन रीडर इनकी सूची बना सके और इनके बीच जा सके।</li>
            <li><strong>फ़ॉर्म:</strong> हर फ़ील्ड का दिखाई देने वाला लेबल है, अनिवार्य फ़ील्ड तारांकन (*) से चिह्नित हैं, और त्रुटियाँ फ़ील्ड के पास शब्दों में बताई जाती हैं।</li>
            <li><strong>लिंक:</strong> लिंक रेखांकित हैं। नई विंडो में खुलने वाला लिंक यह बताता है, और भारत सरकार तथा एसजेवीएन से बाहर की वेबसाइट का लिंक वेबसाइट छोड़ने से पहले आपको सूचित करता है।</li>
          </ul>
          <p>यदि पोर्टल के किसी भाग का आप उपयोग नहीं कर पा रहे हैं, तो कृपया <a href="feedback.php">प्रतिक्रिया</a> पृष्ठ के माध्यम से हमें बताएँ या वेब सूचना प्रबंधक, ईआरपी एवं आईटी अनुप्रयोग प्रभाग को <a href="mailto:cs.sjvn@sjvn.nic.in" lang="en">cs.sjvn@sjvn.nic.in</a> पर लिखें। पूरा <a href="website-policies.php#accessibility">सुगम्यता विवरण</a> पढ़ें।</p>
        </section>

        <section class="gp-sec" id="screen-reader" aria-labelledby="screen-reader-h">
          <h2 id="screen-reader-h"><?= htmlspecialchars($gpSections['screen-reader']) ?></h2>
          <p>यह पोर्टल स्क्रीन रीडर के साथ काम करने के लिए बनाया गया है। स्क्रीन रीडर स्क्रीन पर लिखे पाठ को पढ़कर सुनाता है या उसे ब्रेल डिस्प्ले पर भेजता है। तालिका में सामान्य स्क्रीन रीडर दिए गए हैं; इनमें से अधिकांश निःशुल्क हैं।</p>
          <div class="gp-table-wrap" role="region" aria-labelledby="sr-cap" tabindex="0">
            <table class="gp-table">
              <caption id="sr-cap">स्क्रीन रीडर और उन्हें कहाँ से प्राप्त करें</caption>
              <thead>
                <tr><th scope="col">स्क्रीन रीडर</th><th scope="col">वेबसाइट</th><th scope="col">लाइसेंस</th><th scope="col">किन पर चलता है</th></tr>
              </thead>
              <tbody>
                <tr><th scope="row" lang="en">NonVisual Desktop Access (NVDA)</th><td><a href="https://www.nvaccess.org/" target="_blank" rel="noopener"><span lang="en">www.nvaccess.org</span><?= $gpNew ?><?= $gpExt ?></a></td><td>निःशुल्क</td><td>विंडोज़</td></tr>
                <tr><th scope="row" lang="en">JAWS (Job Access With Speech)</th><td><a href="https://www.freedomscientific.com/products/software/jaws/" target="_blank" rel="noopener"><span lang="en">www.freedomscientific.com</span><?= $gpNew ?><?= $gpExt ?></a></td><td>व्यावसायिक</td><td>विंडोज़</td></tr>
                <tr><th scope="row" lang="en">VoiceOver</th><td><a href="https://www.apple.com/accessibility/" target="_blank" rel="noopener"><span lang="en">www.apple.com/accessibility</span><?= $gpNew ?><?= $gpExt ?></a></td><td>निःशुल्क, अंतर्निहित</td><td>मैकओएस, आईओएस और आईपैडओएस</td></tr>
                <tr><th scope="row" lang="en">TalkBack</th><td><a href="https://support.google.com/accessibility/android" target="_blank" rel="noopener"><span lang="en">support.google.com/accessibility/android</span><?= $gpNew ?><?= $gpExt ?></a></td><td>निःशुल्क, अंतर्निहित</td><td>एंड्रॉइड</td></tr>
                <tr><th scope="row" lang="en">Orca</th><td><a href="https://help.gnome.org/users/orca/stable/" target="_blank" rel="noopener"><span lang="en">help.gnome.org/users/orca</span><?= $gpNew ?><?= $gpExt ?></a></td><td>निःशुल्क</td><td>लिनक्स (<span lang="en">GNOME</span>)</td></tr>
              </tbody>
            </table>
          </div>
        </section>

        <section class="gp-sec" id="text-size" aria-labelledby="text-size-h">
          <h2 id="text-size-h"><?= htmlspecialchars($gpSections['text-size']) ?></h2>
          <p>आप पाठ को दो तरीकों से बड़ा कर सकते हैं। दोनों तरीकों में पृष्ठ सामान्य आकार के दोगुने तक पढ़ने योग्य रहता है।</p>
          <h3>सुगम्यता नियंत्रण से</h3>
          <p>सुगम्यता नियंत्रण खोलें (ऊपर दाईं ओर व्यक्ति वाला आइकन, या फ़ोन पर मेनू में ‘सुगम्यता नियंत्रण’ बटन), फिर पाठ का आकार बढ़ाने के लिए <strong>A+</strong>, घटाने के लिए <strong>A&minus;</strong>, या सामान्य आकार पर लौटने के लिए <strong>A</strong> चुनें।</p>
          <h3>अपने ब्राउज़र से</h3>
          <div class="gp-table-wrap" role="region" aria-labelledby="zoom-cap" tabindex="0">
            <table class="gp-table">
              <caption id="zoom-cap">ब्राउज़र ज़ूम कुंजियाँ</caption>
              <thead>
                <tr><th scope="col">कार्य</th><th scope="col">विंडोज़ और लिनक्स</th><th scope="col">मैकओएस</th></tr>
              </thead>
              <tbody>
                <tr><th scope="row">सब कुछ बड़ा करें</th><td><kbd lang="en">Ctrl</kbd> + <kbd lang="en">+</kbd></td><td><kbd lang="en">Cmd</kbd> + <kbd lang="en">+</kbd></td></tr>
                <tr><th scope="row">सब कुछ छोटा करें</th><td><kbd lang="en">Ctrl</kbd> + <kbd lang="en">-</kbd></td><td><kbd lang="en">Cmd</kbd> + <kbd lang="en">-</kbd></td></tr>
                <tr><th scope="row">सामान्य आकार पर लौटें</th><td><kbd lang="en">Ctrl</kbd> + <kbd lang="en">0</kbd></td><td><kbd lang="en">Cmd</kbd> + <kbd lang="en">0</kbd></td></tr>
              </tbody>
            </table>
          </div>
          <p>फ़ोन या टैबलेट पर ज़ूम करने के लिए दो उंगलियों से पिंच करें, या उपकरण की सुगम्यता सेटिंग्स में बड़ा पाठ आकार चुनें।</p>
        </section>

        <section class="gp-sec" id="pdf" aria-labelledby="pdf-h">
          <h2 id="pdf-h"><?= htmlspecialchars($gpSections['pdf']) ?></h2>
          <p>एसएपी उपयोगकर्ता पुस्तिकाएँ पोर्टेबल डॉक्यूमेंट फ़ॉर्मेट (पीडीएफ़) फ़ाइलें हैं। <a href="pdf.php">उपयोगकर्ता पुस्तिकाएँ</a> लाइब्रेरी की हर पुस्तिका पोर्टल के अपने व्यूअर में खुलती है।</p>
          <ul>
            <li><strong>अपने ब्राउज़र में:</strong> क्रोम, एज, फ़ायरफ़ॉक्स और सफ़ारी के वर्तमान संस्करण बिना किसी प्लग-इन के पीडीएफ़ फ़ाइलें खोलते हैं।</li>
            <li><strong>पीडीएफ़ रीडर में:</strong> किसी पुस्तिका को सहेजकर ऑफ़लाइन पढ़ने के लिए उसे डाउनलोड करें और किसी पीडीएफ़ रीडर, जैसे निःशुल्क <span lang="en">Adobe Acrobat Reader</span>, में खोलें।</li>
          </ul>
          <div class="gp-table-wrap" role="region" aria-labelledby="plugin-cap" tabindex="0">
            <table class="gp-table">
              <caption id="plugin-cap">अन्य प्रकार के दस्तावेज़ों के लिए प्लग-इन</caption>
              <thead>
                <tr><th scope="col">दस्तावेज़ का प्रकार</th><th scope="col">प्लग-इन या रीडर</th><th scope="col">डाउनलोड</th></tr>
              </thead>
              <tbody>
                <tr><th scope="row">पोर्टेबल डॉक्यूमेंट फ़ॉर्मेट (पीडीएफ़) फ़ाइलें</th><td><span lang="en">Adobe Acrobat Reader</span> (निःशुल्क), या ब्राउज़र का अंतर्निहित पीडीएफ़ व्यूअर</td><td><a href="https://get.adobe.com/reader/" target="_blank" rel="noopener"><span lang="en">Adobe Acrobat Reader</span> डाउनलोड करें<?= $gpNew ?><?= $gpExt ?></a></td></tr>
              </tbody>
            </table>
          </div>
          <p>यदि कोई पुस्तिका नहीं खुलती, या स्क्रीन रीडर उसे नहीं पढ़ पाता, तो पुस्तिका के नाम के साथ <a href="mailto:cs.sjvn@sjvn.nic.in" lang="en">cs.sjvn@sjvn.nic.in</a> पर लिखें। हम उसे ऐसे रूप में प्राप्त करने में आपकी सहायता करेंगे जिसका आप उपयोग कर सकें।</p>
        </section>

        <section class="gp-sec" id="languages" aria-labelledby="languages-h">
          <h2 id="languages-h"><?= htmlspecialchars($gpSections['languages']) ?></h2>
          <p>यह पोर्टल अंग्रेज़ी और हिंदी में है। भाषा चुनने के लिए हर पृष्ठ के ऊपर भाषा चयनकर्ता (अ | <span lang="en">A</span>) का उपयोग करें और <span lang="en">English</span> या हिन्दी चुनें। आपकी चुनी हुई भाषा इस उपकरण पर याद रखी जाती है।</p>
          <p>हिंदी संस्करण चरणों में जोड़ा जा रहा है। जिस पृष्ठ का हिंदी अनुवाद अभी उपलब्ध नहीं है, वह अंग्रेज़ी में दिखाया जाता है और उसके ऊपर यह सूचना दी जाती है: “इस पृष्ठ का हिंदी अनुवाद प्रगति पर है।” उपयोगकर्ता पुस्तिकाएँ अंग्रेज़ी में प्रकाशित हैं, इसलिए उनके शीर्षक अंग्रेज़ी में ही दिखाए जाते हैं।</p>
          <p>पोर्टल पर हिंदी पाठ यूनिकोड और नोटो सैंस देवनागरी (<span lang="en">Noto Sans Devanagari</span>) टाइपफ़ेस का उपयोग करता है, इसलिए इसे पढ़ने के लिए आपको कोई फ़ॉन्ट इंस्टॉल करने की आवश्यकता नहीं है।</p>
        </section>

        <section class="gp-sec" id="faq" aria-labelledby="faq-h">
          <h2 id="faq-h"><?= htmlspecialchars($gpSections['faq']) ?></h2>
          <h3>मैं साइन इन कैसे करूँ?</h3>
          <p><strong>साइन इन करें</strong> चुनें, फिर अपना एसजेवीएन ईमेल और पासवर्ड दर्ज करें। इसके बाद अपने फ़ोन पर <span lang="en">Google Authenticator</span> ऐप में दिखाए गए 6 अंकों के कोड से पुष्टि करें (द्वि-कारक प्रमाणीकरण)। पहली बार साइन इन करने पर पोर्टल ऐप सेट करने के लिए एक क्यूआर कोड दिखाता है।</p>
          <h3>मैंने अपना फ़ोन बदल लिया है या खो दिया है। मैं साइन इन कैसे करूँ?</h3>
          <p>कोड आपके पुराने फ़ोन के ऑथेंटिकेटर ऐप से जुड़े होते हैं। अपने नए फ़ोन पर द्वि-कारक प्रमाणीकरण फिर से सेट कराने के लिए ईआरपी एवं आईटी अनुप्रयोग प्रभाग से <a href="mailto:cs.sjvn@sjvn.nic.in" lang="en">cs.sjvn@sjvn.nic.in</a> पर संपर्क करें।</p>
          <h3>कोई पोर्टल क्यों नहीं खुलता?</h3>
          <p>कुछ <a href="portal.php">वेब पोर्टल</a>, जैसे बीआई डैशबोर्ड, केवल एसजेवीएन कार्यालय नेटवर्क पर काम करते हैं। वेब पोर्टल पृष्ठ पर इन्हें चिह्नित किया गया है। किसी कार्यालय कंप्यूटर से फिर प्रयास करें, या ईआरपी दल से संपर्क करें।</p>
          <h3>पोर्टल पर किसी त्रुटि की सूचना मैं कहाँ दूँ?</h3>
          <p><a href="feedback.php">प्रतिक्रिया</a> पृष्ठ का उपयोग करें। हमें पृष्ठ का नाम और त्रुटि बताएँ।</p>
          <h3>हिंदी अनुवाद में त्रुटि की सूचना मैं कैसे दूँ?</h3>
          <p><a href="feedback.php">प्रतिक्रिया</a> पृष्ठ पर “वेबसाइट की सामग्री या टूटा हुआ लिंक” श्रेणी चुनें और पृष्ठ का नाम तथा गलत शब्द या वाक्य बताएँ।</p>
        </section>

        <section class="gp-sec" id="credits" aria-labelledby="credits-h">
          <h2 id="credits-h"><?= htmlspecialchars($gpSections['credits']) ?></h2>
          <p>इस पोर्टल पर उपयोग की गई सतलुज घाटी की तस्वीरें क्रिएटिव कॉमन्स लाइसेंस के अंतर्गत प्रकाशित हैं। उनके स्रोत और लाइसेंस नीचे अंग्रेज़ी में दिए गए हैं:</p>
          <ul lang="en">
            <li>Luhri Hydro Electric Project on Satluj River, Rampur Bsr. (HP), by Vishesh luck, <a href="https://creativecommons.org/licenses/by-sa/4.0" target="_blank" rel="noopener">CC BY-SA 4.0<?= $gpNew ?></a>, via <a href="https://commons.wikimedia.org/wiki/File:Luhri_Hydro_Electric_Project_on_Satluj_River,_Rampur_Bsr._(HP).jpg" target="_blank" rel="noopener">Wikimedia Commons<?= $gpNew ?></a>.</li>
            <li>Karcham, DSC 0769, by Supriya joon, <a href="https://creativecommons.org/licenses/by-sa/4.0" target="_blank" rel="noopener">CC BY-SA 4.0<?= $gpNew ?></a>, via <a href="https://commons.wikimedia.org/wiki/File:Karcham_-_DSC_0769.jpg" target="_blank" rel="noopener">Wikimedia Commons<?= $gpNew ?></a>.</li>
            <li>NH505 Khab Sangam, by Timothy Gonsalves, <a href="https://creativecommons.org/licenses/by-sa/4.0" target="_blank" rel="noopener">CC BY-SA 4.0<?= $gpNew ?></a>, via <a href="https://commons.wikimedia.org/wiki/File:NH505_Khab_Sangam_Jun18_D72_6744.jpg" target="_blank" rel="noopener">Wikimedia Commons<?= $gpNew ?></a>.</li>
          </ul>
          <p>आइकन <span lang="en">Lucide</span> आइकन सेट से लिए गए हैं। एसजेवीएन लोगो एसजेवीएन लिमिटेड की संपत्ति है।</p>
        </section>
        <?php else: ?>
        <section class="gp-sec" id="accessibility" aria-labelledby="accessibility-h">
          <h2 id="accessibility-h"><?= htmlspecialchars($gpSections['accessibility']) ?></h2>
          <p>The SJVN ERP Portal follows the Guidelines for Indian Government Websites and Apps (GIGW 3.0) and aims to meet the Web Content Accessibility Guidelines (WCAG) 2.1 at level AA, so that people who use assistive technologies, a keyboard alone, or a small screen can use it.</p>
          <ul>
            <li><strong>Skip to main content:</strong> the first link on every page. Press <kbd>Tab</kbd> once after a page loads, then <kbd>Enter</kbd>, to jump past the header.</li>
            <li><strong>Accessibility controls:</strong> the person icon at the top right of every page (on a phone, the Accessibility controls button in the Menu) opens a panel to change the text size, switch to dark contrast, invert colours, lower saturation, highlight links, hide images and enlarge the cursor. Your choices are kept on the device you use.</li>
            <li><strong>Keyboard:</strong> <kbd>Tab</kbd> and <kbd>Shift</kbd> + <kbd>Tab</kbd> move between links, buttons and fields; <kbd>Enter</kbd> follows a link; <kbd>Space</kbd> presses a button; <kbd>Esc</kbd> closes a menu or a dialog. In the user manuals library, <kbd>/</kbd> moves to the search box.</li>
            <li><strong>Structure:</strong> each page has one main heading, headings in order, a breadcrumb, and labelled regions, so a screen reader can list them and jump between them.</li>
            <li><strong>Forms:</strong> every field has a visible label, required fields are marked with an asterisk (*), and errors are described in words next to the field.</li>
            <li><strong>Links:</strong> links are underlined. A link that opens a new window says so, and a link to a website outside the Government and SJVN asks you before you leave.</li>
          </ul>
          <p>If you find a part of the portal that you cannot use, please tell us through the <a href="feedback.php">Feedback</a> page or write to the Web Information Manager, ERP &amp; IT Applications Division, at <a href="mailto:cs.sjvn@sjvn.nic.in">cs.sjvn@sjvn.nic.in</a>. Read the full <a href="website-policies.php#accessibility">accessibility statement</a>.</p>
        </section>

        <section class="gp-sec" id="screen-reader" aria-labelledby="screen-reader-h">
          <h2 id="screen-reader-h"><?= htmlspecialchars($gpSections['screen-reader']) ?></h2>
          <p>The portal is built to work with screen readers. A screen reader reads the text on the screen aloud or sends it to a braille display. The table lists common screen readers; most are free.</p>
          <div class="gp-table-wrap" role="region" aria-labelledby="sr-cap" tabindex="0">
            <table class="gp-table">
              <caption id="sr-cap">Screen readers and where to get them</caption>
              <thead>
                <tr><th scope="col">Screen reader</th><th scope="col">Website</th><th scope="col">Licence</th><th scope="col">Works on</th></tr>
              </thead>
              <tbody>
                <tr><th scope="row">NonVisual Desktop Access (NVDA)</th><td><a href="https://www.nvaccess.org/" target="_blank" rel="noopener">www.nvaccess.org<?= $gpNew ?><?= $gpExt ?></a></td><td>Free</td><td>Windows</td></tr>
                <tr><th scope="row">JAWS (Job Access With Speech)</th><td><a href="https://www.freedomscientific.com/products/software/jaws/" target="_blank" rel="noopener">www.freedomscientific.com<?= $gpNew ?><?= $gpExt ?></a></td><td>Commercial</td><td>Windows</td></tr>
                <tr><th scope="row">VoiceOver</th><td><a href="https://www.apple.com/accessibility/" target="_blank" rel="noopener">www.apple.com/accessibility<?= $gpNew ?><?= $gpExt ?></a></td><td>Free, built in</td><td>macOS, iOS and iPadOS</td></tr>
                <tr><th scope="row">TalkBack</th><td><a href="https://support.google.com/accessibility/android" target="_blank" rel="noopener">support.google.com/accessibility/android<?= $gpNew ?><?= $gpExt ?></a></td><td>Free, built in</td><td>Android</td></tr>
                <tr><th scope="row">Orca</th><td><a href="https://help.gnome.org/users/orca/stable/" target="_blank" rel="noopener">help.gnome.org/users/orca<?= $gpNew ?><?= $gpExt ?></a></td><td>Free</td><td>Linux (GNOME)</td></tr>
              </tbody>
            </table>
          </div>
        </section>

        <section class="gp-sec" id="text-size" aria-labelledby="text-size-h">
          <h2 id="text-size-h"><?= htmlspecialchars($gpSections['text-size']) ?></h2>
          <p>You can make the text larger in two ways. Both keep the page readable up to twice the normal size.</p>
          <h3>With the accessibility controls</h3>
          <p>Open the accessibility controls (the person icon at the top right, or on a phone the Accessibility controls button in the Menu), then choose <strong>A+</strong> to increase the text size, <strong>A&minus;</strong> to decrease it, or <strong>A</strong> to go back to the normal size.</p>
          <h3>With your browser</h3>
          <div class="gp-table-wrap" role="region" aria-labelledby="zoom-cap" tabindex="0">
            <table class="gp-table">
              <caption id="zoom-cap">Browser zoom keys</caption>
              <thead>
                <tr><th scope="col">To</th><th scope="col">Windows and Linux</th><th scope="col">macOS</th></tr>
              </thead>
              <tbody>
                <tr><th scope="row">Make everything larger</th><td><kbd>Ctrl</kbd> + <kbd>+</kbd></td><td><kbd>Cmd</kbd> + <kbd>+</kbd></td></tr>
                <tr><th scope="row">Make everything smaller</th><td><kbd>Ctrl</kbd> + <kbd>-</kbd></td><td><kbd>Cmd</kbd> + <kbd>-</kbd></td></tr>
                <tr><th scope="row">Go back to normal size</th><td><kbd>Ctrl</kbd> + <kbd>0</kbd></td><td><kbd>Cmd</kbd> + <kbd>0</kbd></td></tr>
              </tbody>
            </table>
          </div>
          <p>On a phone or tablet, pinch with two fingers to zoom, or set a larger text size in the device's accessibility settings.</p>
        </section>

        <section class="gp-sec" id="pdf" aria-labelledby="pdf-h">
          <h2 id="pdf-h"><?= htmlspecialchars($gpSections['pdf']) ?></h2>
          <p>The SAP user manuals are Portable Document Format (PDF) files. Each manual in the <a href="pdf.php">User Manuals</a> library opens in the portal's own viewer.</p>
          <ul>
            <li><strong>In your browser:</strong> current versions of Chrome, Edge, Firefox and Safari open PDF files without any plug-in.</li>
            <li><strong>In a PDF reader:</strong> to save a manual and read it offline, download it and open it in a PDF reader such as Adobe Acrobat Reader, which is free.</li>
          </ul>
          <div class="gp-table-wrap" role="region" aria-labelledby="plugin-cap" tabindex="0">
            <table class="gp-table">
              <caption id="plugin-cap">Plug-ins for alternate document types</caption>
              <thead>
                <tr><th scope="col">Document type</th><th scope="col">Plug-in or reader</th><th scope="col">Download</th></tr>
              </thead>
              <tbody>
                <tr><th scope="row">Portable Document Format (PDF) files</th><td>Adobe Acrobat Reader (free), or the browser's built-in PDF viewer</td><td><a href="https://get.adobe.com/reader/" target="_blank" rel="noopener">Download Adobe Acrobat Reader<?= $gpNew ?><?= $gpExt ?></a></td></tr>
              </tbody>
            </table>
          </div>
          <p>If a manual does not open, or a screen reader cannot read it, write to <a href="mailto:cs.sjvn@sjvn.nic.in">cs.sjvn@sjvn.nic.in</a> with the manual's name and we will help you get it in a form you can use.</p>
        </section>

        <section class="gp-sec" id="languages" aria-labelledby="languages-h">
          <h2 id="languages-h"><?= htmlspecialchars($gpSections['languages']) ?></h2>
          <p>The portal is in English and Hindi. To choose a language, use the language selector (<span lang="hi">अ</span> | A) at the top of every page and pick <span lang="en">English</span> or <span lang="hi">हिन्दी</span> (Hindi). Your choice is remembered on this device.</p>
          <p>The Hindi version is being added in stages. Where a page is not yet available in Hindi, it is shown in English with the notice “<span lang="hi">इस पृष्ठ का हिंदी अनुवाद प्रगति पर है।</span>” (the Hindi translation of this page is in progress). The user manuals themselves are published in English.</p>
          <p>Hindi text on the portal uses Unicode and the Noto Sans Devanagari typeface, so you do not need to install any font to read it.</p>
        </section>

        <section class="gp-sec" id="faq" aria-labelledby="faq-h">
          <h2 id="faq-h"><?= htmlspecialchars($gpSections['faq']) ?></h2>
          <h3>How do I sign in?</h3>
          <p>Choose <strong>Sign in</strong>, then enter your SJVN email and password. You then confirm with a 6-digit code from the Google Authenticator app on your phone (two-factor authentication). On your first sign-in the portal shows a QR code to set the app up.</p>
          <h3>I have changed or lost my phone. How do I sign in?</h3>
          <p>The codes are tied to the authenticator app on your old phone. Contact the ERP &amp; IT Applications Division at <a href="mailto:cs.sjvn@sjvn.nic.in">cs.sjvn@sjvn.nic.in</a> to have two-factor authentication set up again on your new phone.</p>
          <h3>Why does a portal not open?</h3>
          <p>Some of the <a href="portal.php">Web Portals</a>, such as the BI dashboard, work only on the SJVN office network. They are marked on the Web Portals page. Try again from an office computer, or contact the ERP team.</p>
          <h3>Where do I report a mistake on the portal?</h3>
          <p>Use the <a href="feedback.php">Feedback</a> page. Tell us the page and what is wrong.</p>
          <h3>How do I report a mistake in the Hindi translation?</h3>
          <p>On the <a href="feedback.php">Feedback</a> page, choose the category “Website content or a broken link” and tell us the page and the wrong word or sentence.</p>
        </section>

        <section class="gp-sec" id="credits" aria-labelledby="credits-h">
          <h2 id="credits-h"><?= htmlspecialchars($gpSections['credits']) ?></h2>
          <p>The photographs of the Satluj valley used on this portal are published under a Creative Commons licence. Their sources and licences are:</p>
          <ul>
            <li>Luhri Hydro Electric Project on Satluj River, Rampur Bsr. (HP), by Vishesh luck, <a href="https://creativecommons.org/licenses/by-sa/4.0" target="_blank" rel="noopener">CC BY-SA 4.0<?= $gpNew ?></a>, via <a href="https://commons.wikimedia.org/wiki/File:Luhri_Hydro_Electric_Project_on_Satluj_River,_Rampur_Bsr._(HP).jpg" target="_blank" rel="noopener">Wikimedia Commons<?= $gpNew ?></a>.</li>
            <li>Karcham, DSC 0769, by Supriya joon, <a href="https://creativecommons.org/licenses/by-sa/4.0" target="_blank" rel="noopener">CC BY-SA 4.0<?= $gpNew ?></a>, via <a href="https://commons.wikimedia.org/wiki/File:Karcham_-_DSC_0769.jpg" target="_blank" rel="noopener">Wikimedia Commons<?= $gpNew ?></a>.</li>
            <li>NH505 Khab Sangam, by Timothy Gonsalves, <a href="https://creativecommons.org/licenses/by-sa/4.0" target="_blank" rel="noopener">CC BY-SA 4.0<?= $gpNew ?></a>, via <a href="https://commons.wikimedia.org/wiki/File:NH505_Khab_Sangam_Jun18_D72_6744.jpg" target="_blank" rel="noopener">Wikimedia Commons<?= $gpNew ?></a>.</li>
          </ul>
          <p>Icons are from the Lucide icon set. The SJVN logo is the property of SJVN Limited.</p>
        </section>
        <?php endif; ?>
      </div>
    </div>
  </section>
</main>

<?php include 'footer.php'; ?>
</body>
</html>
