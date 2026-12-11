# SJVN ERP Portal: Hindi glossary

DBIM v3 7.5.2(i), (iii) recommends an organisation glossary so that Hindi terms and transliterations stay the same on every page. This list holds the terms used in `lang/hi.php` and in the Hindi text of `index.php`, `login.php`, `help.php`, `sitemap.php`, `website-policies.php` and `feedback.php`. Use these terms when you add or change Hindi text.

## How the bilingual portal works

- `partials/i18n.php` reads `?lang=en` or `?lang=hi`, remembers it in the cookie `sjvn_lang` (essential, 180 days, SameSite=Lax), and sets `<html lang>`.
- `t('key', 'English fallback')` returns the Hindi string from `lang/hi.php` when the page is in Hindi. If the Hindi string is missing, it returns the English one. `lang/en.php` lists every key with its English text.
- Translated pages: `index.php`, `login.php`, `help.php`, `sitemap.php`, `website-policies.php` and `feedback.php`, plus the header, footer, cookie banner, leave-site dialog and Accessibility Controls on every page.
- On any other page in Hindi, the content stays in English. `<main>` gets `lang="en"`, and the top of the page shows the notice "इस पृष्ठ का हिंदी अनुवाद प्रगति पर है।" (GIGW 5.4.6). To translate such a page, add its strings to `lang/hi.php` and add its file name to `i18n_translated_pages()` in `partials/i18n.php`.
- These stay in English inside Hindi text, marked `lang="en"`: manual titles, product and app names (Google Authenticator, Adobe Acrobat Reader, NVDA), web addresses, email addresses, keyboard keys and licence names.
- Abbreviations are transliterated in Devanagari, as is usual in Government of India Hindi (ईआरपी, एसएपी). Expand an abbreviation at its first use on a page, for example "उद्यम संसाधन नियोजन (ईआरपी)".
- Dates use DD.MM.YYYY in both languages. Numbers use international (Latin) digits, as Article 343(1) of the Constitution provides.

## Organisation and Government

| English | Hindi |
|---|---|
| SJVN Limited | एसजेवीएन लिमिटेड |
| SJVN | एसजेवीएन |
| Ministry of Power, Government of India | विद्युत मंत्रालय, भारत सरकार |
| Government of India | भारत सरकार |
| Government of Himachal Pradesh | हिमाचल प्रदेश सरकार |
| Public Sector Undertaking | सार्वजनिक क्षेत्र का उपक्रम |
| Central Public Sector Enterprise (CPSE) | केंद्रीय सार्वजनिक क्षेत्र उद्यम (सीपीएसई) |
| Navratna | नवरत्न |
| ERP & IT Applications Division | ईआरपी एवं आईटी अनुप्रयोग प्रभाग |
| Web Information Manager | वेब सूचना प्रबंधक |
| administrator | प्रशासक |
| National Portal of India | भारत का राष्ट्रीय पोर्टल |
| MyGov | माईगव |
| Indian Computer Emergency Response Team (CERT-In) | भारतीय कंप्यूटर आपात प्रतिक्रिया दल (CERT-In) |

## Portal and navigation

| English | Hindi |
|---|---|
| ERP Portal | ईआरपी पोर्टल |
| Home | मुखपृष्ठ |
| About Us | हमारे बारे में |
| User Manuals | उपयोगकर्ता पुस्तिकाएँ |
| manual / manuals | पुस्तिका / पुस्तिकाएँ |
| guide | मार्गदर्शिका |
| Web Portals | वेब पोर्टल |
| Holiday Calendar | अवकाश कैलेंडर |
| holiday | अवकाश |
| Contact Us | संपर्क करें |
| Sitemap | साइटमैप |
| Help | सहायता |
| Feedback | प्रतिक्रिया |
| Website Policies | वेबसाइट नीतियाँ |
| Terms and Conditions | नियम और शर्तें |
| Related Links | संबंधित लिंक |
| Archives | अभिलेखागार |
| USEFUL LINKS | उपयोगी लिंक |
| Last updated on: | अंतिम अद्यतन: |
| Skip to main content | मुख्य सामग्री पर जाएँ |
| Screen reader access | स्क्रीन रीडर एक्सेस |
| Language | भाषा |
| Translate this page! | इस पृष्ठ का अनुवाद करें! |
| Search | खोजें (action), खोज (noun) |
| Menu | मेनू |
| Dashboard | डैशबोर्ड |
| Documents (Document Management System) | दस्तावेज़ (दस्तावेज़ प्रबंधन प्रणाली) |
| audit log | लेखापरीक्षा लॉग |
| Image credits | चित्र आभार |
| Cookie settings | कुकी सेटिंग्स |
| (opens in a new window) | (नई विंडो में खुलता है) |
| (opens in a new tab) | (नई विंडो में खुलता है) (the same words as "new window", so that `assets/external-links.js`, which looks for "नई विंडो", does not add a second notice) |
| The Hindi translation of this page is in progress. | इस पृष्ठ का हिंदी अनुवाद प्रगति पर है। |

## Sign in and security

| English | Hindi |
|---|---|
| Sign in | साइन इन करें (button), साइन इन (noun) |
| Sign out | साइन आउट |
| Email | ईमेल |
| Password | पासवर्ड |
| Two-factor authentication (2FA) | द्वि-कारक प्रमाणीकरण |
| authenticator app | ऑथेंटिकेटर ऐप |
| Google Authenticator | गूगल ऑथेंटिकेटर in running text; "Google Authenticator" (lang="en") where the user has to find the app by name |
| 6-digit code | 6 अंकों का कोड |
| QR code | क्यूआर कोड |
| key (secret) | कुंजी |
| Verify | सत्यापित करें |
| required | अनिवार्य |
| All fields marked with an asterisk (*) are required. | तारांकन (*) से चिह्नित सभी फ़ील्ड अनिवार्य हैं। |
| one-way hash | एकतरफ़ा हैश |
| security audit | सुरक्षा लेखापरीक्षा |

## Accessibility Controls

| English | Hindi |
|---|---|
| Accessibility Controls | सुगम्यता नियंत्रण |
| accessibility | सुगम्यता |
| Text size | पाठ का आकार |
| Increase / Decrease / Default text size | पाठ का आकार बढ़ाएँ / घटाएँ / पाठ का सामान्य आकार |
| Dark contrast | डार्क कंट्रास्ट |
| Invert colours | रंग उलटें |
| Saturation | संतृप्ति |
| Highlight links | लिंक हाइलाइट करें |
| Hide images | चित्र छिपाएँ |
| Big cursor | बड़ा कर्सर |
| Reset all settings | सभी सेटिंग्स रीसेट करें |
| on / off | चालू / बंद |

## SAP modules and portals

Manual titles stay in English. Module and portal names are translated as below.

| English | Hindi |
|---|---|
| SAP Finance | एसएपी वित्त |
| Finance | वित्त |
| Human resource (HR) | मानव संसाधन |
| Employee Self Service (ESS) | कर्मचारी स्व-सेवा (ईएसएस) |
| Plant maintenance | संयंत्र अनुरक्षण |
| Operation and plant maintenance | प्रचालन एवं संयंत्र अनुरक्षण |
| Material management | सामग्री प्रबंधन |
| Resettlement and rehabilitation (R&R) | पुनर्स्थापन एवं पुनर्वास (आर एंड आर) |
| Project system | परियोजना प्रणाली |
| Township billing | टाउनशिप बिलिंग |
| File life cycle management (FLM) | फ़ाइल जीवन चक्र प्रबंधन (एफ़एलएम) |
| Commercial billing | वाणिज्यिक बिलिंग |
| Sales and distribution | बिक्री एवं वितरण |
| Vendor invoice tracking system | विक्रेता बीजक ट्रैकिंग प्रणाली |
| Litigation management | मुकदमा प्रबंधन |
| Material dispatch clearance | सामग्री प्रेषण निकासी |
| Customer satisfaction index | ग्राहक संतुष्टि सूचकांक |
| Engineering drawing system | इंजीनियरिंग ड्राइंग प्रणाली |
| Ex-employees | पूर्व कर्मचारी |
| Gate pass | गेट पास |
| BI dashboard | बीआई डैशबोर्ड |
| Management SAC dashboard | प्रबंधन एसएसी डैशबोर्ड |
| procurement | प्रापण |
| assets | परिसंपत्तियाँ |
| ledger | खाता-बही |
| invoice | बीजक |
| payslip | वेतन पर्ची |
| office network only | केवल कार्यालय नेटवर्क |
| project site | परियोजना स्थल |

## Policies

| English | Hindi |
|---|---|
| Copyright policy | कॉपीराइट नीति |
| Hyperlinking policy | हाइपरलिंकिंग नीति |
| Privacy policy | गोपनीयता नीति |
| Disclaimer | अस्वीकरण |
| Accessibility statement | सुगम्यता विवरण |
| Content archival policy | सामग्री संग्रह नीति |
| Content review policy | सामग्री समीक्षा नीति |
| Contingency management plan | आकस्मिकता प्रबंधन योजना |
| Security policy | सुरक्षा नीति |
| Digital Personal Data Protection Act, 2023 | डिजिटल व्यक्तिगत डेटा संरक्षण अधिनियम, 2023 |
| cookie / cookies | कुकी / कुकीज़ |
| essential / optional functional cookies | आवश्यक / वैकल्पिक कार्यात्मक कुकीज़ |

## Days and holidays

| English | Hindi |
|---|---|
| Monday … Sunday | सोमवार, मंगलवार, बुधवार, गुरुवार, शुक्रवार, शनिवार, रविवार |
| Today | आज |
| Republic Day | गणतंत्र दिवस |
| Holi | होली |
| Buddha Purnima | बुद्ध पूर्णिमा |
| Bakrid | बकरीद |
| Independence Day | स्वतंत्रता दिवस |
| Gandhi Jayanti | गांधी जयंती |
| Dussehra | दशहरा |
| Guru Nanak Jayanti | गुरु नानक जयंती |
| Christmas | क्रिसमस |
