# EYP PHP

Laravel'den bağımsız EYP kütüphanesinin başlangıcıdır. Sınırlı ZIP okuma ve OPC
ilişkileri/içerik türleri ve EYP bileşenlerini inceleme, genel OPC yazma ve sürüme
özel imza özeti hazırlama desteği içerir. **Tam EYP veya OPC uygunluğu, XML şema
doğrulaması, imza/mühür, şifreleme ve nihai EYP üretimi henüz uygulanmamıştır.**
Kontrollerin başarılı olması arşivin güvenilir veya geçerli bir EYP olduğu anlamına gelmez.

PHP 8.2+ ile `zip`, `dom` ve `libxml` uzantıları gereklidir. Composer ile otomatik
yükleme kurulduktan sonra:

```php
use Eyp\Archive\ArchiveInspector;

$entries = (new ArchiveInspector())->inspect('/path/to/package.eyp');
```

`ArchiveLimits` ile arşiv, dosya sayısı, tekil/toplam açılmış boyut ve sıkıştırma
oranı sınırları değiştirilebilir. `ArchiveInspector` yalnızca ZIP meta verisini
inceler; `BoundedArchive::read()` girişleri sınırlı okur ve boyut/CRC kontrolü yapar.
CRC, kriptografik bütünlük veya imza doğrulaması değildir. Okunan bileşen belleğe
alınır; büyük dosyalar için uygun sınırlar belirlenmelidir. Şifreli EYP, ZIP
şifrelemesiyle aynı şey değildir; ZIP düzeyinde şifreli girişler reddedilir.

```php
use Eyp\Opc\PackageReader;

$package = new PackageReader('/path/to/package.eyp');
foreach ($package->rootRelationships() as $relationship) {
    if (!$relationship->external) {
        $bytes = $package->readPart($relationship->partName, 4 * 1024 * 1024);
    }
}
```

`relationshipsFor($partName)` bileşene ait ilişkileri döndürür; dış hedefler hiçbir
şekilde indirilmez. XML içinde DTD reddedilir. Bu ilk okuyucu tüm OPC URI
çeşitlerini desteklemez; güvenlik için kodlanmış yol ayırıcı/nokta ve bazı belirsiz
yolları reddeder. Hata, eksik doğrulama sonucu olarak değerlendirilmelidir.

```php
use Eyp\Inspection\PackageInspector;
use Eyp\Opc\PackageReader;

$result = (new PackageInspector())->inspect(new PackageReader('/path/to/package.eyp'));
echo $result->core?->version ?? 'Bilinmiyor';
foreach ($result->componentsOf('elektronik_imza') as $signature) {
    echo $signature->partName;
}
```

İnceleme, Core alanlarını ve bilinen kök/bileşen ilişkilerini listeler. Bu bilgiler
paketin geçerli olduğu veya imzanın doğrulandığı anlamına gelmez. Core sürümü
yalnızca belgede yazan değerdir; özellikle 2.0/2.1 uyumluluğu bu alandan otomatik
tespit edilmez. Eksik Core `null` döner; yinelenen Core ve alanlar hata oluşturur.

Üç rehber sürümü için imzalanacak paket özeti hazırlanabilir:

```php
use Eyp\Creation\SignaturePreparation;
use Eyp\Version;

$prepared = (new SignaturePreparation())->prepare(
    Version::V2_1,
    '01234567-89AB-CDEF-0123-456789ABCDEF',
    'UstYazi/yazi.pdf',
    $pdfBytes,
    $ustveriXml,
    attachments: ['Ekler/ek.pdf' => $ekBytes],
);
$imzalanacakXml = $prepared->packageDigest;
```

1.3 için `$recipientXml` zorunludur, 2.x şifresiz paket hazırlığında verilmez.
Üstveri XML'i ve varsa Belge Hedef çağıran tarafından sağlanır; yalnız kök,
namespace ve üstverideki `BelgeId` eşitliği kontrol edilir. XSD, eklerin
üstveriyle tutarlılığı, PDF/A, sürüm kurallarının tamamı, paraf ve harici
bileşenler henüz doğrulanmaz veya oluşturulmaz. `PreparedSignature` yalnızca
imzalanacak baytları korur; imza, nihai özet ve mühür olmadan geçerli EYP değildir.
İmzalanan baytlar değişirse hazırlık yeniden yapılmalıdır.

`SealPreparation`, bir `SignatureVerifier` uygulamasının paket imzasını doğrulaması
sonrasında Core, imza, paket özeti ve ilgili bileşenler için mühürlenecek Nihai
Özet'i hazırlar. 2.x için Nihai Üstveri gereklidir; 1.3'te Nihai Özet ve mühür
seçimlidir. Sınıf, hazırlanmış paket özetini yeniden hesaplayarak bileşenlerin
değişmediğini kontrol eder. Core ve Nihai Üstveri XML'leri çağıran tarafından
sağlanır ve yalnızca temel yapı kontrollerinden geçirilir.

```php
use Eyp\Creation\SealPreparation;

// $signatureVerifier, SignatureVerifier sözleşmesini uygulayan gerçek doğrulayıcıdır.
$seal = (new SealPreparation($signatureVerifier))->prepare(
    $prepared,
    $cadesSignature,
    $coreXml,
    $nihaiUstveriXml, // 1.3 için null
);
$muhurlenecekXml = $seal->finalDigest;
```

Kütüphane henüz bir `SignatureVerifier` gerçekleştirmesi içermez. Üretimde bu
arayüzü uygulayan sağlayıcı tümleşik CAdES imzasının içeriğini, profilini, güven
zincirini, iptal ve zaman damgası durumunu doğrulamalı; doğrulama tamamlanamazsa
hata vermelidir. Testlerdeki sahte doğrulayıcı gerçek imza doğrulaması değildir.
Hazırlanan Nihai Özet bir mühür değildir; mühür alınıp doğrulanmadıkça 2.x paketi
tamamlanmış sayılmaz.

`DigestBuilder` 1.3 için tek, 2.x için biri SHA-512 olmak üzere iki farklı özet
algoritmasıyla paket/nihai ve 2.x paraf özeti üretir. `PackageWriter` parçaları ve
OPC ilişkilerini yazar, mevcut hedef dosyayı değiştirmez. Bu düşük seviyeli yazıcı
tek başına EYP oluşturmaz, şema ve paket kurallarını kontrol etmez. Hedef dosya
sisteminde aynı dizinde geçici dosya ve hard link desteği gerektirir.

Özet bileşenindeki başvuruların içeriğini kontrol etmek için:

```php
use Eyp\Digest\DigestVerifier;

$report = (new DigestVerifier())->verify($package, 'PaketOzeti/PaketOzeti.xml', 'PaketOzeti', 2);
foreach ($report->checks as $check) {
    echo $check->uri . ': ' . $check->status->value . PHP_EOL;
}
```

Şema ana sürümü (`1` veya `2`) ve özet türü çağıran tarafından verilmelidir;
2.0 ile 2.1 aynı şema ana sürümünü kullanabilir. SHA-256/384/512 için sonuçlar
`match`, `mismatch`, `missing`, `external` veya `unsupported_algorithm` olarak
ayrı raporlanır. Eksik veya harici dosyalar otomatik geçerli/geçersiz sayılmaz.
Bu kontrol özetin kendisinin imzalandığını, bütün zorunlu bileşenleri kapsadığını
veya algoritma politikasına uyduğunu doğrulamaz; XSD, imza, mühür, mevzuat ve
paket kuralları doğrulamasının yerine geçmez.

Geliştirme kontrolü: `composer dump-autoload && composer test`.

Referans olarak çalışma alanındaki 1.3, 2.0 ve 2.1 teknik rehberleri kullanılır.
Resmi şemalar ve bağımsız uyumluluk örnekleri henüz projeye eklenmedi; bunların
kaynağı ve dağıtım izinleri doğrulanmadan üretim uyumluluğu iddia edilmemelidir.
