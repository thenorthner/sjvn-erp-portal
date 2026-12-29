<?php
/* Website Policies (DBIM v3 5.6; GIGW 3.0 4.1.1 Q3-Q5, 5.1.4, 5.1.8, 5.3.3, 5.4.3, 5.4.4; checklist 4, 8.4):
   copyright, hyperlinking, privacy, terms and conditions (with the disclaimer), accessibility statement,
   content archival, content review, contingency management and security. Standard GIGW-style text for
   SJVN Limited; the Web Information Manager approves and reviews it. Anchors are linked from the footer
   (#terms), Help (#accessibility) and Archives (#content-archival). */
require_once __DIR__ . '/partials/i18n.php';   /* English / Hindi (lang/hi.php "policies.*"; the Hindi body is below) */
$hi = i18n_lang() === 'hi';
$pageTitle    = t('policies.page_title', 'Website Policies | SJVN ERP Portal');
$pageDesc     = t('policies.page_desc', 'Website policies of the SJVN ERP Portal: copyright, hyperlinking, privacy, terms and conditions, accessibility, content archival, content review, contingency management and security.');
$pageKeywords = 'SJVN website policies, copyright policy, hyperlinking policy, privacy policy, terms and conditions, disclaimer, accessibility statement, content archival policy, content review policy, contingency management, security policy';
$pageKey      = 'policies';
$pageUpdated  = '2026-12-10';
include 'partials/head.php';
$gpRaw = static fn(string $k, string $f): string => function_exists('t') ? (string) t($k, $f) : $f;
$gpT   = static fn(string $k, string $f): string => htmlspecialchars($gpRaw($k, $f), ENT_QUOTES, 'UTF-8');
$gpSections = [
    'copyright'       => $gpRaw('policies.toc.copyright', 'Copyright policy'),
    'hyperlinking'    => $gpRaw('policies.toc.hyperlinking', 'Hyperlinking policy'),
    'privacy'         => $gpRaw('policies.toc.privacy', 'Privacy policy'),
    'terms'           => $gpRaw('policies.toc.terms', 'Terms and conditions'),
    'accessibility'   => $gpRaw('policies.toc.accessibility', 'Accessibility statement'),
    'content-archival'=> $gpRaw('policies.toc.archival', 'Content archival policy'),
    'content-review'  => $gpRaw('policies.toc.review', 'Content review policy'),
    'contingency'     => $gpRaw('policies.toc.contingency', 'Contingency management plan'),
    'security'        => $gpRaw('policies.toc.security', 'Security policy'),
];
$wim = 'Web Information Manager, ERP &amp; IT Applications Division, SJVN Limited, at <a href="mailto:cs.sjvn@sjvn.nic.in">cs.sjvn@sjvn.nic.in</a>';
$wimHi = 'वेब सूचना प्रबंधक, ईआरपी एवं आईटी अनुप्रयोग प्रभाग, एसजेवीएन लिमिटेड (<a href="mailto:cs.sjvn@sjvn.nic.in" lang="en">cs.sjvn@sjvn.nic.in</a>)';
?>
</head>
<body>
<?php include 'header.php'; ?>

<main id="main-content" tabindex="-1">
  <section class="gp-banner" aria-labelledby="page-h">
    <div class="wrap">
      <?php $crumbs = [[$gpRaw('policies.title', 'Website Policies')]]; $crumbsClass = 'crumbs--inline'; include 'partials/breadcrumb.php'; ?>
      <h1 id="page-h"><?= $gpT('policies.title', 'Website Policies') ?></h1>
      <p class="gp-lead"><?= $gpT('policies.lead', 'The rules for using the SJVN ERP Portal, how SJVN Limited looks after your information, and how the portal\'s content is kept accurate, accessible and secure.') ?></p>
    </div>
  </section>

  <section class="gp-body" aria-label="<?= $gpT('policies.title', 'Website Policies') ?>">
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
        <?php if ($hi): /* Hindi version of the policies (standard GIGW-style Hindi; terms: docs/glossary-hi.md) */ ?>
        <section class="gp-sec" id="copyright" aria-labelledby="copyright-h">
          <h2 id="copyright-h"><?= htmlspecialchars($gpSections['copyright']) ?></h2>
          <p>एसजेवीएन ईआरपी पोर्टल पर उपलब्ध सामग्री, जिसमें उपयोगकर्ता पुस्तिकाएँ भी शामिल हैं, का पुनरुत्पादन <?= $wimHi ?> को लिखकर अनुमति लेने के बाद निःशुल्क किया जा सकता है। सामग्री का पुनरुत्पादन सही-सही किया जाना चाहिए और इसका उपयोग अपमानजनक ढंग से या भ्रामक संदर्भ में नहीं किया जाना चाहिए। जहाँ कहीं भी सामग्री प्रकाशित की जाए या दूसरों को दी जाए, वहाँ स्रोत का प्रमुखता से उल्लेख किया जाना चाहिए।</p>
          <p>यह अनुमति ऐसी किसी सामग्री पर लागू नहीं होती जिसे किसी तृतीय पक्ष के कॉपीराइट के रूप में चिह्नित किया गया है, जैसे <a href="help.php#credits">चित्र आभार</a> में सूचीबद्ध तस्वीरें, जिनके अपने लाइसेंस हैं, या सॉफ़्टवेयर विक्रेताओं के उत्पाद-नाम और लोगो। ऐसी सामग्री के पुनरुत्पादन की अनुमति संबंधित कॉपीराइट धारक से प्राप्त की जानी चाहिए।</p>
        </section>

        <section class="gp-sec" id="hyperlinking" aria-labelledby="hyperlinking-h">
          <h2 id="hyperlinking-h"><?= htmlspecialchars($gpSections['hyperlinking']) ?></h2>
          <h3>बाहरी वेबसाइटों के लिंक</h3>
          <p>इस पोर्टल पर कई स्थानों पर आपको अन्य वेबसाइटों और पोर्टलों के लिंक मिलेंगे। ये लिंक आपकी सुविधा के लिए दिए गए हैं। एसजेवीएन लिमिटेड लिंक की गई वेबसाइटों की सामग्री या विश्वसनीयता के लिए उत्तरदायी नहीं है और उनमें व्यक्त विचारों का अनिवार्य रूप से समर्थन नहीं करता। इस पोर्टल पर किसी लिंक की उपस्थिति या उसकी सूची को किसी भी प्रकार का समर्थन नहीं माना जाना चाहिए। एसजेवीएन लिमिटेड इस बात की गारंटी नहीं दे सकता कि ये लिंक हर समय काम करेंगे, और लिंक किए गए पृष्ठों की उपलब्धता पर उसका कोई नियंत्रण नहीं है।</p>
          <p>जब कोई लिंक भारत सरकार और एसजेवीएन के डोमेन से बाहर की किसी वेबसाइट पर ले जाता है, तो पोर्टल वेबसाइट छोड़ने से पहले आपको सूचित करता है।</p>
          <h3>अन्य वेबसाइटों से इस पोर्टल के लिंक</h3>
          <p>इस पोर्टल पर उपलब्ध जानकारी से सीधे लिंक करने पर हमें कोई आपत्ति नहीं है, और इसके लिए किसी पूर्व अनुमति की आवश्यकता नहीं है। तथापि, हम चाहेंगे कि आप इस पोर्टल के किसी भी लिंक के बारे में हमें सूचित करें, ताकि उसमें होने वाले किसी भी परिवर्तन या अद्यतन की जानकारी हम आपको दे सकें। हम अपने पृष्ठों को आपकी वेबसाइट के फ़्रेम में लोड करने की अनुमति नहीं देते: इस पोर्टल के पृष्ठ उपयोगकर्ता की नई खुली ब्राउज़र विंडो में ही खुलने चाहिए।</p>
        </section>

        <section class="gp-sec" id="privacy" aria-labelledby="privacy-h">
          <h2 id="privacy-h"><?= htmlspecialchars($gpSections['privacy']) ?></h2>
          <p>एसजेवीएन ईआरपी पोर्टल का उपयोग एसजेवीएन लिमिटेड के कर्मचारी करते हैं। एसजेवीएन लिमिटेड डिजिटल व्यक्तिगत डेटा संरक्षण अधिनियम, 2023 के अनुसार व्यक्तिगत डेटा का प्रसंस्करण करता है और केवल वही जानकारी एकत्र करता है जो पोर्टल के काम करने के लिए आवश्यक है।</p>
          <h3>हम क्या एकत्र करते हैं</h3>
          <ul>
            <li><strong>साइन इन करते समय:</strong> आपका एसजेवीएन ईमेल पता, आपका पासवर्ड (केवल एकतरफ़ा हैश के रूप में संग्रहीत, कभी भी पढ़ने योग्य रूप में नहीं) और वह गुप्त कुंजी जो द्वि-कारक प्रमाणीकरण के लिए आपके खाते को आपके ऑथेंटिकेटर ऐप से जोड़ती है।</li>
            <li><strong>पोर्टल का उपयोग करते समय:</strong> वेब सर्वर हर अनुरोध के तकनीकी विवरण दर्ज करता है, जैसे इंटरनेट प्रोटोकॉल (आईपी) पता, ब्राउज़र का प्रकार, दिनांक और समय, तथा देखे गए पृष्ठ। इन अभिलेखों का उपयोग केवल पोर्टल को सुरक्षित और कार्यशील रखने के लिए किया जाता है, और सुरक्षा के लिए या कानून द्वारा अपेक्षित होने के अतिरिक्त इनका उपयोग आगंतुकों की पहचान के लिए नहीं किया जाता।</li>
            <li><strong>लेखापरीक्षा अभिलेख:</strong> साइन इन और साइन आउट, साइन इन के असफल प्रयास, उपयोगकर्ता खातों में परिवर्तन और दस्तावेज़ प्रबंधन प्रणाली में दस्तावेज़ों पर की गई कार्रवाइयाँ उपयोगकर्ता, दिनांक और समय, आईपी पते और ब्राउज़र के प्रकार के साथ एक लेखापरीक्षा लॉग में दर्ज की जाती हैं, ताकि सुरक्षा के लिए पोर्टल के उपयोग की जाँच की जा सके।</li>
            <li><strong>दस्तावेज़:</strong> दस्तावेज़ प्रबंधन प्रणाली में आपके द्वारा अपलोड की गई फ़ाइलें, उनके नाम, संस्करण और वे व्यक्ति जिनके साथ वे साझा की गई हैं। इन तक पहुँच उस प्रणाली में निर्धारित भूमिकाओं और साझाकरण के अनुसार होती है।</li>
            <li><strong>कुकीज़:</strong> पोर्टल आपको साइन इन रखने के लिए एक आवश्यक सत्र कुकी का उपयोग करता है, और आपकी कुकी संबंधी पसंद तथा आपकी चुनी हुई भाषा याद रखता है। वैकल्पिक कार्यात्मक कुकीज़ एम्बेड की गई सामग्री, जैसे संपर्क पृष्ठ पर मानचित्र, द्वारा केवल तभी सेट की जाती हैं जब आप उन्हें स्वीकार करते हैं। <a href="cookie-settings.php">कुकी सेटिंग्स</a> देखें।</li>
            <li><strong>फ़ॉन्ट:</strong> पोर्टल का टाइपफ़ेस <span lang="en">Google Fonts</span> से लोड होता है, जिसे फ़ॉन्ट फ़ाइलें भेजते समय आपके ब्राउज़र का आईपी पता और प्रकार प्राप्त होता है।</li>
          </ul>
          <h3>हम इसका उपयोग और संरक्षण कैसे करते हैं</h3>
          <p>व्यक्तिगत डेटा का उपयोग केवल कर्मचारियों को पोर्टल की सेवाएँ प्रदान करने के लिए किया जाता है। इसे बेचा नहीं जाता, और कानून द्वारा अपेक्षित होने के अतिरिक्त इसे किसी अन्य संगठन के साथ साझा नहीं किया जाता। इस तक पहुँच एसजेवीएन लिमिटेड के अधिकृत कर्मचारियों तक सीमित होनी चाहिए, इसे भारत में ही संग्रहीत किया जाना चाहिए, और आवश्यकता न रहने पर इसे हटा दिया जाना चाहिए।</p>
          <h3>आपके अधिकार</h3>
          <p>आप अपने बारे में रखे गए व्यक्तिगत डेटा को देखने, उसमें सुधार करने या उसे मिटाने का अनुरोध कर सकते हैं, और <a href="cookie-settings.php">कुकी सेटिंग्स</a> पृष्ठ पर किसी भी समय वैकल्पिक कुकीज़ के लिए अपनी सहमति वापस ले सकते हैं। अपने व्यक्तिगत डेटा से संबंधित किसी भी प्रश्न या शिकायत के लिए <?= $wimHi ?> को लिखें।</p>
          <p>प्रतिक्रिया फ़ॉर्म आपका नाम, ईमेल पता, श्रेणी और संदेश पोर्टल पर संग्रहीत करता है और उन्हें ईआरपी एवं आईटी अनुप्रयोग प्रभाग को ईमेल करता है, ताकि वह आपको उत्तर दे सके और पोर्टल में सुधार कर सके। जिस पृष्ठ से आप आए और आपका आईपी पता भी साथ में रखा जाता है; आईपी पता केवल फ़ॉर्म के दुरुपयोग को रोकने के लिए।</p>
        </section>

        <section class="gp-sec" id="terms" aria-labelledby="terms-h">
          <h2 id="terms-h"><?= htmlspecialchars($gpSections['terms']) ?></h2>
          <p>यह पोर्टल एसजेवीएन लिमिटेड का है, जो विद्युत मंत्रालय के अधीन भारत सरकार का एक सार्वजनिक क्षेत्र का उपक्रम है। इसकी सामग्री एसजेवीएन लिमिटेड के ईआरपी एवं आईटी अनुप्रयोग प्रभाग द्वारा प्रकाशित और प्रबंधित की जाती है।</p>
          <p>यह पोर्टल एसजेवीएन लिमिटेड के कर्मचारियों और अधिकृत उपयोगकर्ताओं के लिए है। आपको अपना पासवर्ड और ऑथेंटिकेटर ऐप अपने तक ही सीमित रखना चाहिए, पोर्टल के उन भागों तक पहुँचने का प्रयास नहीं करना चाहिए जिनके उपयोग के लिए आप अधिकृत नहीं हैं, और पोर्टल का ऐसा कोई उपयोग नहीं करना चाहिए जिससे उसके कार्य या अन्य उपयोगकर्ताओं को हानि पहुँचे।</p>
          <h3>अस्वीकरण</h3>
          <p>यद्यपि इस पोर्टल की सामग्री की सटीकता और सामयिकता सुनिश्चित करने के लिए हर संभव प्रयास किया गया है, फिर भी इसे कानून का कथन नहीं माना जाना चाहिए या किसी कानूनी उद्देश्य के लिए इसका उपयोग नहीं किया जाना चाहिए। किसी भी अस्पष्टता या संदेह की स्थिति में उपयोगकर्ताओं को सलाह दी जाती है कि वे ईआरपी एवं आईटी अनुप्रयोग प्रभाग से, या एसजेवीएन लिमिटेड के संबंधित विभाग से इसका सत्यापन करें और उचित व्यावसायिक सलाह प्राप्त करें।</p>
          <p>किसी भी स्थिति में एसजेवीएन लिमिटेड इस पोर्टल के उपयोग से, या डेटा के उपयोग अथवा उपयोग की हानि से, उत्पन्न या उससे संबंधित किसी भी व्यय, हानि या क्षति के लिए, जिसमें अप्रत्यक्ष या परिणामी हानि या क्षति भी शामिल है, उत्तरदायी नहीं होगा।</p>
          <p>भारत सरकार की अन्य वेबसाइटों के लिंक आपकी सुविधा के लिए दिए गए हैं; उनकी सामग्री से संबंधित किसी भी प्रश्न के लिए कृपया उस वेबसाइट के स्वामी संगठन से संपर्क करें। गैर-सरकारी वेबसाइटों के लिंक शामिल करने का अर्थ एसजेवीएन लिमिटेड द्वारा उनका समर्थन नहीं है, और एसजेवीएन लिमिटेड उनकी सामग्री या गोपनीयता नीतियों के लिए उत्तरदायी नहीं है।</p>
          <p>ये नियम और शर्तें भारत के कानूनों द्वारा शासित होंगी और उन्हीं के अनुसार इनकी व्याख्या की जाएगी। इनके अंतर्गत उत्पन्न होने वाला कोई भी विवाद भारत के न्यायालयों के क्षेत्राधिकार के अधीन होगा।</p>
        </section>

        <section class="gp-sec" id="accessibility" aria-labelledby="accessibility-h">
          <h2 id="accessibility-h"><?= htmlspecialchars($gpSections['accessibility']) ?></h2>
          <p>एसजेवीएन लिमिटेड यह सुनिश्चित करने के लिए प्रतिबद्ध है कि एसजेवीएन ईआरपी पोर्टल उसके सभी उपयोगकर्ताओं के लिए सुगम हो, चाहे वे कोई भी उपकरण या प्रौद्योगिकी उपयोग करें और उनकी क्षमता कुछ भी हो। यह पोर्टल भारत सरकार की वेबसाइटों और ऐप्स के लिए दिशानिर्देश (<span lang="en">GIGW 3.0</span>) का पालन करता है और वेब सामग्री सुगम्यता दिशानिर्देश (<span lang="en">WCAG</span>) 2.1 के स्तर एए के अनुरूप होने का लक्ष्य रखता है।</p>
          <p>पोर्टल का उपयोग केवल कीबोर्ड से और स्क्रीन रीडर के साथ किया जा सकता है, इसके पाठ को बिना किसी सामग्री की हानि के दोगुने आकार तक बड़ा किया जा सकता है, और सुगम्यता नियंत्रण में कंट्रास्ट, लिंक हाइलाइट करने और अन्य सेटिंग्स उपलब्ध हैं। इनके उपयोग की जानकारी के लिए <a href="help.php#accessibility">सहायता</a> देखें।</p>
          <h3>ज्ञात सीमाएँ</h3>
          <p>कुछ पुरानी उपयोगकर्ता पुस्तिकाएँ ऐसी पीडीएफ़ फ़ाइलें हैं जो अभी स्क्रीन रीडर के लिए पूरी तरह सुगम नहीं हो सकतीं। इनकी समीक्षा करके इन्हें सुगम संस्करणों से बदला जाना है। यदि आप कोई पुस्तिका नहीं पढ़ पा रहे हैं, तो हमें लिखें; हम वह जानकारी ऐसे रूप में प्राप्त करने में आपकी सहायता करेंगे जिसका आप उपयोग कर सकें।</p>
          <p>पोर्टल का हिंदी संस्करण चरणों में जोड़ा जा रहा है। जिन पृष्ठों का हिंदी अनुवाद अभी उपलब्ध नहीं है, वे अंग्रेज़ी में दिखाए जाते हैं। उपयोगकर्ता पुस्तिकाएँ अंग्रेज़ी में हैं।</p>
          <h3>प्रतिक्रिया</h3>
          <p>यदि आपको पोर्टल के किसी भी भाग का उपयोग करने में कठिनाई होती है, तो कृपया <a href="feedback.php">प्रतिक्रिया</a> पृष्ठ के माध्यम से हमें बताएँ या <?= $wimHi ?> को लिखें। हमें पृष्ठ का पता और समस्या बताएँ, ताकि हम उसे ठीक कर सकें।</p>
        </section>

        <section class="gp-sec" id="content-archival" aria-labelledby="content-archival-h">
          <h2 id="content-archival-h"><?= htmlspecialchars($gpSections['content-archival']) ?></h2>
          <p>पोर्टल की सामग्री को अद्यतन रखा जाता है। समय-संवेदी सामग्री, जैसे सूचनाएँ, परिपत्र और घोषणाएँ, वैधता या समाप्ति तिथि के साथ प्रकाशित की जाती है। समाप्त होने पर, या किसी उपयोगकर्ता पुस्तिका के नए संस्करण से बदले जाने पर, उसे मुख्य पृष्ठों से हटाकर संग्रहीत करने की तिथि के साथ <a href="archives.php">अभिलेखागार</a> में रखा जाता है।</p>
          <ul>
            <li><strong>अवकाश कैलेंडर:</strong> किसी वर्ष का कैलेंडर वर्ष समाप्त होने के बाद अभिलेखागार में चला जाता है।</li>
            <li><strong>उपयोगकर्ता पुस्तिकाएँ:</strong> नया संस्करण आने पर पुस्तिका अपने संस्करण और जारी होने की तिथि के साथ अभिलेखागार में चली जाती है।</li>
            <li><strong>सूचनाएँ और परिपत्र:</strong> अपनी समाप्ति तिथि पर अभिलेखागार में चले जाते हैं।</li>
          </ul>
          <p>संग्रहीत सामग्री तब तक रखी जाती है जब तक वह संदर्भ के लिए उपयोगी रहती है, उसके बाद वेब सूचना प्रबंधक के अनुमोदन से उसे हटा दिया जाता है। जिस सामग्री की कोई समाप्ति तिथि नहीं है, जैसे ये नीतियाँ, वह पोर्टल पर बनी रहती है और सामग्री समीक्षा नीति के अंतर्गत उसकी समीक्षा की जाती है।</p>
        </section>

        <section class="gp-sec" id="content-review" aria-labelledby="content-review-h">
          <h2 id="content-review-h"><?= htmlspecialchars($gpSections['content-review']) ?></h2>
          <p>पोर्टल की सामग्री की नियमित समीक्षा की जाती है ताकि वह सटीक, प्रासंगिक और सुगम बनी रहे। हर पृष्ठ के नीचे वह तिथि दिखाई जाती है जिस दिन उसे अंतिम बार अद्यतन किया गया था।</p>
          <ul>
            <li><strong>उपयोगकर्ता पुस्तिकाएँ:</strong> जब भी उनमें वर्णित एसएपी प्रक्रिया बदलती है, उनकी समीक्षा की जाती है।</li>
            <li><strong>अवकाश कैलेंडर:</strong> जब एसजेवीएन लिमिटेड नए वर्ष की अवकाश सूची जारी करता है, तब इसकी समीक्षा की जाती है।</li>
            <li><strong>वेब पोर्टल लिंक और संपर्क विवरण:</strong> इनकी नियमित जाँच की जाती है, और किसी परिवर्तन की जानकारी मिलते ही इन्हें ठीक किया जाता है।</li>
            <li><strong>नीतियाँ और सहायता पृष्ठ:</strong> वेब सूचना प्रबंधक द्वारा नियमित समय-सारणी पर और किसी दिशानिर्देश या कानून में परिवर्तन होने पर इनकी समीक्षा की जाती है।</li>
          </ul>
          <p>लिंक की नियमित जाँच की जाती है ताकि पोर्टल पर कोई टूटा हुआ लिंक न रहे। प्रकाशन से पहले सामग्री की ईआरपी एवं आईटी अनुप्रयोग प्रभाग द्वारा समीक्षा और अनुमोदन किया जाता है। <a href="feedback.php">प्रतिक्रिया</a> पृष्ठ के माध्यम से सूचित त्रुटियाँ सत्यापित होते ही ठीक की जाती हैं।</p>
        </section>

        <section class="gp-sec" id="contingency" aria-labelledby="contingency-h">
          <h2 id="contingency-h"><?= htmlspecialchars($gpSections['contingency']) ?></h2>
          <p>पोर्टल कर्मचारियों के लिए हर समय उपलब्ध होना चाहिए। यह योजना बताती है कि एसजेवीएन लिमिटेड उन घटनाओं पर कैसे कार्रवाई करता है जिनसे पोर्टल अनुपलब्ध हो सकता है या उसकी सामग्री गलत हो सकती है।</p>
          <ul>
            <li><strong>विरूपण या सुरक्षा में सेंध:</strong> यदि पोर्टल विरूपित हो जाता है या उसकी सुरक्षा में सेंध लगती है, तो उसे तुरंत ऑफ़लाइन करके उसके स्थान पर एक सूचना लगाई जाती है, कारण का पता लगाकर उसे ठीक किया जाता है, और सत्यापित पोर्टल को एक स्वच्छ बैकअप से बहाल किया जाता है।</li>
            <li><strong>डेटा की हानि या विकृति:</strong> पोर्टल के डेटा का नियमित बैकअप लिया जाना चाहिए, जिसकी प्रतियाँ वेब सर्वर से अलग रखी जाएँ, ताकि उसे बहाल किया जा सके।</li>
            <li><strong>नेटवर्क या होस्टिंग की विफलता:</strong> होस्टिंग सेवा प्रदाता अपनी सहमत पुनर्प्राप्ति व्यवस्था के अंतर्गत सेवा बहाल करता है, और ईआरपी एवं आईटी अनुप्रयोग प्रभाग के माध्यम से उपयोगकर्ताओं को सूचित किया जाता है।</li>
            <li><strong>प्राकृतिक आपदा:</strong> पोर्टल को होस्टिंग सेवा प्रदाता की आपदा पुनर्प्राप्ति व्यवस्था से बहाल किया जाता है।</li>
          </ul>
          <p>सुरक्षा संबंधी घटनाओं की सूचना आवश्यकतानुसार भारतीय कंप्यूटर आपात प्रतिक्रिया दल (<span lang="en">CERT-In</span>) को और, जहाँ लागू हो, <span lang="en">NIC-CERT</span> को दी जाती है। ईआरपी एवं आईटी अनुप्रयोग प्रभाग इस योजना के हर चरण के लिए उत्तरदायी व्यक्तियों के संपर्क विवरण रखता है।</p>
        </section>

        <section class="gp-sec" id="security" aria-labelledby="security-h">
          <h2 id="security-h"><?= htmlspecialchars($gpSections['security']) ?></h2>
          <p>एसजेवीएन लिमिटेड <span lang="en">GIGW 3.0</span> की सुरक्षा अपेक्षाओं और <span lang="en">CERT-In</span> के मार्गदर्शन के अनुसार पोर्टल और उसके उपयोगकर्ताओं की जानकारी की सुरक्षा करता है।</p>
          <ul>
            <li>पोर्टल तक सभी पहुँच सुरक्षित कनेक्शन (<span lang="en">HTTPS</span>) से होनी चाहिए।</li>
            <li>साइन इन करने के लिए पासवर्ड और ऑथेंटिकेटर ऐप से प्राप्त एकबारगी कोड (द्वि-कारक प्रमाणीकरण) आवश्यक है।</li>
            <li>हर उपयोगकर्ता केवल वही देखता है जिसकी अनुमति उसकी भूमिका देती है। प्रशासनिक कार्य केवल अधिकृत प्रशासकों तक सीमित हैं।</li>
            <li>पासवर्ड केवल एकतरफ़ा हैश के रूप में संग्रहीत किए जाते हैं।</li>
            <li>साइन इन, खाते में परिवर्तन और दस्तावेज़ों पर की गई कार्रवाइयाँ एक छेड़छाड़-प्रकट लेखापरीक्षा लॉग में दर्ज की जाती हैं, जिसे केवल अधिकृत व्यक्ति पढ़ सकते हैं।</li>
            <li>पोर्टल को लाइव होने से पहले और महत्वपूर्ण परिवर्तनों के बाद सुरक्षा लेखापरीक्षा में सफल होना चाहिए, और इसके सॉफ़्टवेयर को अद्यतन रखा जाना चाहिए।</li>
            <li>उपयोगकर्ताओं को अपने पासवर्ड या ऑथेंटिकेटर कोड साझा नहीं करने चाहिए, और साझा कंप्यूटरों पर साइन आउट करना चाहिए।</li>
          </ul>
          <p>यदि आपको पोर्टल पर कोई ऐसी बात दिखाई दे जो सुरक्षा समस्या हो सकती है, तो उसकी सूचना तुरंत <?= $wimHi ?> को दें। स्वयं उसका परीक्षण या दुरुपयोग करने का प्रयास न करें।</p>
        </section>
        <?php else: ?>
        <section class="gp-sec" id="copyright" aria-labelledby="copyright-h">
          <h2 id="copyright-h"><?= htmlspecialchars($gpSections['copyright']) ?></h2>
          <p>Material on the SJVN ERP Portal, including the user manuals, may be reproduced free of charge after taking permission by writing to the <?= $wim ?>. The material must be reproduced accurately and must not be used in a derogatory manner or in a misleading context. Wherever the material is published or issued to others, the source must be acknowledged prominently.</p>
          <p>This permission does not extend to material identified as the copyright of a third party, such as the photographs listed under <a href="help.php#credits">Image credits</a>, which carry their own licences, or the product names and logos of software vendors. Permission to reproduce such material must be obtained from the copyright holder.</p>
        </section>

        <section class="gp-sec" id="hyperlinking" aria-labelledby="hyperlinking-h">
          <h2 id="hyperlinking-h"><?= htmlspecialchars($gpSections['hyperlinking']) ?></h2>
          <h3>Links to external websites</h3>
          <p>At many places on this portal you will find links to other websites and portals. These links are provided for your convenience. SJVN Limited is not responsible for the contents or reliability of linked websites and does not necessarily endorse the views expressed in them. The presence of a link or its listing on this portal should not be taken as an endorsement of any kind. SJVN Limited cannot guarantee that these links will work all the time and has no control over the availability of linked pages.</p>
          <p>When a link leads to a website outside the Government of India and SJVN domains, the portal tells you before you leave.</p>
          <h3>Links to this portal from other websites</h3>
          <p>We do not object to you linking directly to the information hosted on this portal, and no prior permission is needed for it. However, we would like you to inform us about any links to this portal, so that we can tell you about changes or updates. We do not permit our pages to be loaded into frames on your website: they must open in a newly opened browser window of the user.</p>
        </section>

        <section class="gp-sec" id="privacy" aria-labelledby="privacy-h">
          <h2 id="privacy-h"><?= htmlspecialchars($gpSections['privacy']) ?></h2>
          <p>The SJVN ERP Portal is used by employees of SJVN Limited. SJVN Limited processes personal data in line with the Digital Personal Data Protection Act, 2023 and collects only what the portal needs to work.</p>
          <h3>What we collect</h3>
          <ul>
            <li><strong>When you sign in:</strong> your SJVN email address, your password (stored only as a one-way hash, never in readable form) and the secret that links your account to your authenticator app for two-factor authentication.</li>
            <li><strong>While you use the portal:</strong> the web server records technical details of each request, such as the Internet Protocol (IP) address, the browser type, the date and time, and the pages visited. These records are used only to keep the portal secure and working, and are not used to identify visitors except where required for security or by law.</li>
            <li><strong>Audit records:</strong> signing in and out, failed sign-in attempts, changes to user accounts and actions on documents in the Document Management System are recorded in an audit log with the user, the date and time, the IP address and the browser type, so that the use of the portal can be checked for security.</li>
            <li><strong>Documents:</strong> files that you upload to the Document Management System, with their names, versions and the people they are shared with. Access to them follows the roles and sharing set in that system.</li>
            <li><strong>Cookies:</strong> the portal uses an essential session cookie to keep you signed in, and remembers your cookie choice and your language choice. Optional functional cookies are set by embedded content, such as the map on the Contact page, only if you accept them. See <a href="cookie-settings.php">Cookie Settings</a>.</li>
            <li><strong>Fonts:</strong> the portal's typeface is loaded from Google Fonts, which receives your browser's IP address and type when it serves the font files.</li>
          </ul>
          <h3>How we use and protect it</h3>
          <p>Personal data is used only to provide the portal's services to employees. It is not sold, and it is not shared with any other organisation except where required by law. Access to it must be limited to authorised staff of SJVN Limited, it must be stored within India, and it must be deleted when it is no longer needed.</p>
          <h3>Your rights</h3>
          <p>You may ask to see, correct or erase the personal data held about you, and you may withdraw consent for optional cookies at any time on the <a href="cookie-settings.php">Cookie Settings</a> page. For any question or grievance about your personal data, write to the <?= $wim ?>.</p>
          <p>The Feedback form stores your name, email address, category and message on the portal and emails them to the ERP &amp; IT Applications Division, so that it can answer you and improve the portal. The page you came from and your IP address are kept with them, the address only to stop misuse of the form.</p>
        </section>

        <section class="gp-sec" id="terms" aria-labelledby="terms-h">
          <h2 id="terms-h"><?= htmlspecialchars($gpSections['terms']) ?></h2>
          <p>This portal is owned by SJVN Limited, a Public Sector Undertaking of the Government of India under the Ministry of Power. Its content is published and managed by the ERP &amp; IT Applications Division of SJVN Limited.</p>
          <p>The portal is intended for employees and authorised users of SJVN Limited. You must keep your password and authenticator app to yourself, must not try to reach parts of the portal you are not authorised to use, and must not use the portal in any way that harms its working or other users.</p>
          <h3>Disclaimer</h3>
          <p>Though all efforts have been made to ensure the accuracy and currency of the content on this portal, it should not be construed as a statement of law or used for any legal purposes. In case of any ambiguity or doubt, users are advised to verify with the ERP &amp; IT Applications Division, or with the relevant department of SJVN Limited, and to obtain appropriate professional advice.</p>
          <p>Under no circumstances will SJVN Limited be liable for any expense, loss or damage, including indirect or consequential loss or damage, or any expense, loss or damage whatsoever arising from the use, or loss of use, of data, arising out of or in connection with the use of this portal.</p>
          <p>Links to other Government of India websites are provided for your convenience; for any question about their content, please contact the organisation that owns that website. The inclusion of links to non-government websites does not imply endorsement by SJVN Limited, which is not responsible for their content or privacy policies.</p>
          <p>These terms and conditions shall be governed by and construed in accordance with the laws of India. Any dispute arising under them shall be subject to the jurisdiction of the courts of India.</p>
        </section>

        <section class="gp-sec" id="accessibility" aria-labelledby="accessibility-h">
          <h2 id="accessibility-h"><?= htmlspecialchars($gpSections['accessibility']) ?></h2>
          <p>SJVN Limited is committed to making the SJVN ERP Portal accessible to all its users, whatever device, technology or ability they have. The portal follows the Guidelines for Indian Government Websites and Apps (GIGW 3.0) and aims to conform to the Web Content Accessibility Guidelines (WCAG) 2.1 at level AA.</p>
          <p>The portal can be used with a keyboard alone and with screen readers, its text can be enlarged to twice its size without loss of content, and it offers contrast, link highlighting and other settings in the accessibility controls. See <a href="help.php#accessibility">Help</a> for how to use them.</p>
          <h3>Known limitations</h3>
          <p>Some older user manuals are PDF files that may not yet be fully accessible to screen readers. They are to be reviewed and replaced with accessible versions. If you cannot read a manual, write to us and we will help you get the information in a form you can use.</p>
          <p>The Hindi version of the portal is being added in stages. Pages that are not yet translated are shown in English. The user manuals are in English.</p>
          <h3>Feedback</h3>
          <p>If you have a problem using any part of the portal, please tell us through the <a href="feedback.php">Feedback</a> page or write to the <?= $wim ?>. Tell us the page address and the problem, so we can fix it.</p>
        </section>

        <section class="gp-sec" id="content-archival" aria-labelledby="content-archival-h">
          <h2 id="content-archival-h"><?= htmlspecialchars($gpSections['content-archival']) ?></h2>
          <p>Content on the portal is kept current. Time-sensitive content, such as notices, circulars and announcements, is published with a validity or expiry date. When it expires, or when a user manual is replaced by a newer version, it is removed from the main pages and moved to <a href="archives.php">Archives</a>, with the date on which it was archived.</p>
          <ul>
            <li><strong>Holiday calendars:</strong> the calendar of a year moves to Archives after the year ends.</li>
            <li><strong>User manuals:</strong> a manual moves to Archives when a new version replaces it, with its version and release date.</li>
            <li><strong>Notices and circulars:</strong> move to Archives on their expiry date.</li>
          </ul>
          <p>Archived content is kept for as long as it remains useful for reference, after which it is removed with the approval of the Web Information Manager. Content that has no expiry, such as these policies, stays on the portal and is reviewed under the content review policy.</p>
        </section>

        <section class="gp-sec" id="content-review" aria-labelledby="content-review-h">
          <h2 id="content-review-h"><?= htmlspecialchars($gpSections['content-review']) ?></h2>
          <p>The content of the portal is reviewed regularly so that it stays accurate, relevant and accessible. Each page shows the date on which it was last updated, at the bottom of the page.</p>
          <ul>
            <li><strong>User manuals:</strong> reviewed whenever the SAP process they describe changes.</li>
            <li><strong>Holiday calendar:</strong> reviewed when SJVN Limited issues the holiday list for a new year.</li>
            <li><strong>Web portal links and contact details:</strong> checked regularly, and corrected as soon as a change is known.</li>
            <li><strong>Policies and help pages:</strong> reviewed by the Web Information Manager on a regular schedule and whenever a guideline or law changes.</li>
          </ul>
          <p>Links are checked regularly so that no broken links remain on the portal. Content goes through a review and approval step by the ERP &amp; IT Applications Division before it is published. Errors reported through the <a href="feedback.php">Feedback</a> page are corrected as soon as they are verified.</p>
        </section>

        <section class="gp-sec" id="contingency" aria-labelledby="contingency-h">
          <h2 id="contingency-h"><?= htmlspecialchars($gpSections['contingency']) ?></h2>
          <p>The portal must be available to employees at all times. This plan sets out how SJVN Limited responds to events that could make it unavailable or wrong.</p>
          <ul>
            <li><strong>Defacement or compromise:</strong> if the portal is defaced or compromised, it is taken offline at once and replaced with a notice, the cause is found and fixed, and the verified portal is restored from a clean backup.</li>
            <li><strong>Data loss or corruption:</strong> the portal's data must be backed up regularly, with copies kept away from the web server, so that it can be restored.</li>
            <li><strong>Network or hosting failure:</strong> the hosting service provider restores the service under its agreed recovery arrangements, and users are informed through the ERP &amp; IT Applications Division.</li>
            <li><strong>Natural calamity or disaster:</strong> the portal is restored from the disaster recovery arrangements of the hosting service provider.</li>
          </ul>
          <p>Security incidents are reported to the Indian Computer Emergency Response Team (CERT-In) and, where applicable, to NIC-CERT, as required. The ERP &amp; IT Applications Division keeps the contact details of the people responsible for each step of this plan.</p>
        </section>

        <section class="gp-sec" id="security" aria-labelledby="security-h">
          <h2 id="security-h"><?= htmlspecialchars($gpSections['security']) ?></h2>
          <p>SJVN Limited protects the portal and its users' information following the security requirements of GIGW 3.0 and the guidance of CERT-In.</p>
          <ul>
            <li>All access to the portal must use a secure connection (HTTPS).</li>
            <li>Signing in needs a password and a one-time code from an authenticator app (two-factor authentication).</li>
            <li>Each user sees only what their role allows. Administrative functions are limited to authorised administrators.</li>
            <li>Passwords are stored only as one-way hashes.</li>
            <li>Sign-ins, account changes and document actions are recorded in a tamper-evident audit log that only authorised people can read.</li>
            <li>The portal must pass a security audit before it goes live and after significant changes, and its software must be kept up to date.</li>
            <li>Users must not share their passwords or authenticator codes, and must sign out on shared computers.</li>
          </ul>
          <p>If you notice anything that could be a security problem on the portal, report it at once to the <?= $wim ?>. Do not try to test or exploit it yourself.</p>
        </section>
        <?php endif; ?>
      </div>
    </div>
  </section>
</main>

<?php include 'footer.php'; ?>
</body>
</html>
