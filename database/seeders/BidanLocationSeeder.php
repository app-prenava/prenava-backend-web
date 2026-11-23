<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Models\User;
use App\Models\BidanLocation;
use App\Models\BidanApplication;
use App\Models\BidanSubscription;
use App\Models\SubscriptionPlan;

class BidanLocationSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $plan = SubscriptionPlan::firstOrCreate(
            ['name' => 'Mitra Tahunan'],
            [
                'description'   => 'Paket kemitraan bidan terverifikasi 1 tahun',
                'price'         => 500000,
                'duration_days' => 365,
                'features'      => ['Listing Terverifikasi', 'Janji Temu', 'Konsultasi'],
                'is_active'     => true,
                'sort_order'    => 1,
            ]
        );

        $partnerBidans = [
            [
                'email'            => 'bidan.rita@prenava.com',
                'name'             => 'Bidan Rita, S.Tr.Keb',
                'tempat_praktik'   => 'PMB Bidan Rita Coblong',
                'alamat_praktik'   => 'Jl. Ir. H. Juanda No. 112, Lebakgede, Kec. Coblong, Kota Bandung',
                'kota'             => 'Bandung',
                'kecamatan'        => 'Coblong',
                'district_code'    => '327302',
                'telepon'          => '081234567890',
                'spesialisasi'     => 'Asuhan Kehamilan & Persalinan Normal',
                'str_number'       => 'STR-3273020199',
                'sip_number'       => 'SIPB-3273020888',
                'lat'              => -6.88985000,
                'lng'              => 107.61312000,
                'notes'            => 'Pemeriksaan kehamilan (ANC), cek Hb, dan detak jantung janin',
                'operating_hours'  => ['display' => 'Senin - Sabtu, 08.00 - 20.00 WIB (Persalinan 24 Jam)'],
            ],
            [
                'email'            => 'bidan.tati@prenava.com',
                'name'             => 'Bidan Hj. Tati Karwati, S.ST., Bdn.',
                'tempat_praktik'   => 'PMB Bidan Hj. Tati Karwati',
                'alamat_praktik'   => 'Jl. Buah Batu No. 184, Cijagra, Kec. Lengkong, Kota Bandung',
                'kota'             => 'Bandung',
                'kecamatan'        => 'Lengkong',
                'district_code'    => '327313',
                'telepon'          => '081321987654',
                'spesialisasi'     => 'Kebidanan Komunitas & Konselor Laktasi',
                'str_number'       => 'STR-3273130198',
                'sip_number'       => 'SIPB-3273130887',
                'lat'              => -6.93942000,
                'lng'              => 107.62561000,
                'notes'            => 'Periksa kehamilan, konseling laktasi, dan imunisasi dasar',
                'operating_hours'  => ['display' => 'Setiap Hari, 07.30 - 21.00 WIB (Persalinan 24 Jam)'],
            ],
            [
                'email'            => 'bidan.siti@prenava.com',
                'name'             => 'Bidan Siti Rahmawati, A.Md.Keb',
                'tempat_praktik'   => 'PMB Bidan Siti Rahmawati',
                'alamat_praktik'   => 'Jl. Dr. Djunjunan No. 105, Pajajaran, Kec. Cicendo, Kota Bandung',
                'kota'             => 'Bandung',
                'kecamatan'        => 'Cicendo',
                'district_code'    => '327306',
                'telepon'          => '081298761234',
                'spesialisasi'     => 'Pemantauan Kehamilan & Senam Hamil',
                'str_number'       => 'STR-3273060197',
                'sip_number'       => 'SIPB-3273060886',
                'lat'              => -6.89624000,
                'lng'              => 107.58845000,
                'notes'            => 'Konsultasi Buku KIA dan pemantauan Doppler detak jantung janin',
                'operating_hours'  => ['display' => 'Senin - Sabtu, 08.00 - 19.00 WIB'],
            ],
        ];

        foreach ($partnerBidans as $item) {
            $user = User::firstOrCreate(
                ['email' => $item['email']],
                [
                    'name'              => $item['name'],
                    'password'          => Hash::make('password123'),
                    'role'              => 'bidan',
                    'is_active'         => true,
                    'email_verified_at' => $now,
                ]
            );

            // Bidan Application
            $application = BidanApplication::updateOrCreate(
                ['email' => $item['email']],
                [
                    'subscription_plan_id' => $plan->subscription_plan_id,
                    'full_name'            => $item['name'],
                    'phone'                => $item['telepon'],
                    'bidan_name'           => $item['tempat_praktik'],
                    'spesialisasi'         => $item['spesialisasi'],
                    'full_address'         => $item['alamat_praktik'],
                    'province'             => 'Jawa Barat',
                    'province_code'        => '32',
                    'city'                 => 'Kota Bandung',
                    'regency_code'         => '3273',
                    'district'             => $item['kecamatan'],
                    'district_code'        => $item['district_code'],
                    'lat'                  => $item['lat'],
                    'lng'                  => $item['lng'],
                    'str_number'           => $item['str_number'],
                    'sip_number'           => $item['sip_number'],
                    'status'               => BidanApplication::STATUS_APPROVED,
                    'approved_at'          => $now,
                ]
            );

            // Bidan Subscription
            BidanSubscription::updateOrCreate(
                [
                    'user_id'              => $user->user_id,
                    'bidan_application_id' => $application->bidan_application_id,
                ],
                [
                    'subscription_plan_id' => $plan->subscription_plan_id,
                    'start_date'           => $now->toDateString(),
                    'end_date'             => $now->copy()->addYear()->toDateString(),
                    'status'               => BidanSubscription::STATUS_ACTIVE,
                    'amount_paid'          => 500000,
                ]
            );

            // Profile
            DB::table('bidan_profile')->updateOrInsert(
                ['user_id' => $user->user_id],
                [
                    'photo'                    => 'profiles/bidan/photo.jpg',
                    'tempat_praktik'           => $item['tempat_praktik'],
                    'alamat_praktik'           => $item['alamat_praktik'],
                    'kota_tempat_praktik'      => $item['kota'],
                    'kecamatan_tempat_praktik' => $item['kecamatan'],
                    'telepon_tempat_praktik'   => $item['telepon'],
                    'spesialisasi'             => $item['spesialisasi'],
                    'regency_code'             => '3273',
                    'district_code'            => $item['district_code'],
                    'str_number'               => $item['str_number'],
                    'sip_number'               => $item['sip_number'],
                    'is_verified_partner'      => true,
                    'created_at'               => $now,
                    'updated_at'               => $now,
                ]
            );

            // Location
            BidanLocation::updateOrCreate(
                [
                    'bidan_id'   => $user->user_id,
                    'is_primary' => true,
                ],
                [
                    'lat'             => $item['lat'],
                    'lng'             => $item['lng'],
                    'address_label'   => $item['tempat_praktik'] . ' (' . $item['alamat_praktik'] . ')',
                    'phone_override'  => $item['telepon'],
                    'notes'           => $item['notes'],
                    'operating_hours' => $item['operating_hours'],
                    'is_active'       => true,
                ]
            );
        }
    }
}
