<?php
namespace App\Services\Speedmap;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Pricing\PriceResolverService;
/** Customer catalogue for the 18 verification services. Provider name
 * never appears in customer copy. Prices admin-editable via
 * SystemSetting speedmap_price_{slug}; agent 10% discount NIN only. */
class SpeedmapCatalog
{
    public static function all(): array
    {
        $f = fn($n,$l,$t='text',$r=true,$p='') => ['name'=>$n,'label'=>$l,'type'=>$t,'required'=>$r,'placeholder'=>$p];
        return [
        'nin-basic'=>['title'=>'NIN Verification (Basic)','desc'=>'Confirm a NIN and get name, date of birth and photo.','cost'=>60,'price'=>150,'nin'=>true,'premium'=>true,'fields'=>[$f('nin','NIN','text',true,'11-digit NIN')]],
        'nin-advanced'=>['title'=>'NIN Verification (Advanced)','desc'=>'Full NIN record: names, gender, photo, address, origin and next of kin. Premium ID card included.','cost'=>100,'price'=>200,'nin'=>true,'premium'=>true,'fields'=>[$f('nin','NIN','text',true,'11-digit NIN')]],
        'share-code'=>['title'=>'NIN by Share Code','desc'=>'Full NIN record using a 6-character share code. Premium ID card included.','cost'=>100,'price'=>200,'nin'=>true,'premium'=>true,'fields'=>[$f('share_code','Share Code','text',true,'6 characters')]],
        'bvn'=>['title'=>'BVN Verification','desc'=>'Confirm a BVN and get core identity details.','cost'=>65,'price'=>150,'fields'=>[$f('bvn','BVN','text',true,'11-digit BVN')]],
        'bvn-advanced'=>['title'=>'BVN Verification (Advanced)','desc'=>'Full BVN record with photo, address and enrolment details.','cost'=>100,'price'=>250,'fields'=>[$f('bvn','BVN','text',true,'11-digit BVN')]],
        'phone'=>['title'=>'Phone Identity Lookup','desc'=>'Identify the owner linked to a phone number.','cost'=>50,'price'=>150,'nin'=>true,'fields'=>[$f('phone','Phone Number','tel',true,'0803 000 0000')]],
        'face'=>['title'=>'Face Match','desc'=>'Match a live selfie against the BVN photo record.','cost'=>120,'price'=>300,'fields'=>[$f('bvn','BVN','text',true,'11-digit BVN'),$f('image','Selfie Photo','file')]],
        'liveness'=>['title'=>'Liveness Check','desc'=>'Confirm a selfie is a live person, not a photo or screen.','cost'=>150,'price'=>300,'fields'=>[$f('image','Selfie Photo','file')]],
        'bank-account'=>['title'=>'Bank Account Verification','desc'=>'Confirm account name and bank details before payment.','cost'=>25,'price'=>100,'fields'=>[$f('account_number','Account Number','text',true,'10 digits'),$f('bank_code','Bank Code','text',true,'e.g. 058'),$f('expected_name','Expected Name','text',false,'Optional')]],
        'business'=>['title'=>'Business Verification (CAC)','desc'=>'Confirm a registered business by RC number.','cost'=>250,'price'=>500,'fields'=>[$f('rc_number','RC Number','text',true,'RC1234567')]],
        'passport'=>['title'=>'Passport Verification','desc'=>'Verify an international passport number.','cost'=>200,'price'=>500,'fields'=>[$f('passport_number','Passport Number','text',true,'A12345678')]],
        'drivers-licence'=>['title'=>"Driver's Licence Verification",'desc'=>"Verify a driver's licence number.",'cost'=>200,'price'=>500,'fields'=>[$f('license_number','Licence Number','text',true,'Licence number')]],
        'voters-card'=>['title'=>"Voter's Card Verification",'desc'=>"Verify a voter's card by VIN.",'cost'=>150,'price'=>400,'fields'=>[$f('vin','VIN','text',true,'Voter identification number')]],
        'aml'=>['title'=>'AML Screening','desc'=>'Screen a name against sanctions and PEP lists.','cost'=>150,'price'=>400,'fields'=>[$f('name','Full Name'),$f('date_of_birth','Date of Birth','date',false)]],
        'fraud-signals'=>['title'=>'Fraud Signals','desc'=>'SIM swap, watchlist and risk signals for a phone or BVN.','cost'=>200,'price'=>500,'fields'=>[$f('phone','Phone Number','tel',false),$f('bvn','BVN','text',false)]],
        'transfer-check'=>['title'=>'Transfer Check','desc'=>'Check a transfer destination for fraud risk before sending.','cost'=>15,'price'=>100,'fields'=>[$f('account_number','Account Number'),$f('bank_code','Bank Code','text',true,'e.g. 058'),$f('amount','Amount (₦)','number'),$f('expected_name','Expected Name','text',false)]],
        'document'=>['title'=>'Document Verification','desc'=>'Upload a photo of the card or slip. We extract and verify the details.','cost'=>250,'price'=>500,'fields'=>[$f('document_type','Document Type','select'),$f('front_image','Photo of Card / Slip','file'),$f('selfie_image','Selfie (optional)','file',false)]],
        'otp'=>['title'=>'OTP Ownership Check','desc'=>'Send a one-time code to confirm phone ownership.','cost'=>15,'price'=>50,'fields'=>[$f('phone','Phone Number','tel',true,'0803 000 0000')]],
        ];
    }
    public static function get(string $slug): ?array { return self::all()[$slug] ?? null; }
    public static function price(string $slug, $user = null): float
    {
        $svc = self::get($slug); if (!$svc) return 0;
        $set = SystemSetting::get('speedmap_price_' . str_replace('-','_',$slug));
        $price = is_numeric($set) && (float)$set > 0 ? (float)$set : (float)$svc['price'];
        if (!empty($svc['nin']) && $user instanceof User && PriceResolverService::isEligibleAgent($user)) {
            $price = round($price * (1 - PriceResolverService::agentDiscountPercent()/100), 2);
        }
        return $price;
    }
}
