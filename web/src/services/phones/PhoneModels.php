<?php
/**
 * Desk phone models known to the provisioning page and their key counts.
 *
 * keys:     programmable keys on the phone itself (all pages of the screen).
 * exp_keys: keys per expansion module (0 = no module written for this model).
 * exp_max:  how many expansion modules the model takes.
 *
 * A model added here shows up in the forms and gets its vendor's template;
 * a new vendor also needs a PhoneTemplate subclass (see PhoneTemplates::forVendor()).
 */
final class PhoneModels
{
    public const MODELS = [
        // Yealink (EXP40: 20x2; EXP43/EXP50: 20x3 per module)
        'yealink-t19pe2' => ['vendor' => 'yealink', 'label' => 'Yealink T19P E2', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t21p' => ['vendor' => 'yealink', 'label' => 'Yealink T21P', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t21pe2' => ['vendor' => 'yealink', 'label' => 'Yealink T21P E2', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t23g' => ['vendor' => 'yealink', 'label' => 'Yealink T23G', 'keys' => 3, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t27g' => ['vendor' => 'yealink', 'label' => 'Yealink T27G', 'keys' => 21, 'exp_keys' => 40, 'exp_max' => 6],
        'yealink-t29g' => ['vendor' => 'yealink', 'label' => 'Yealink T29G', 'keys' => 27, 'exp_keys' => 40, 'exp_max' => 6],
        'yealink-t30' => ['vendor' => 'yealink', 'label' => 'Yealink T30', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t30p' => ['vendor' => 'yealink', 'label' => 'Yealink T30P', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t31' => ['vendor' => 'yealink', 'label' => 'Yealink T31', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t31p' => ['vendor' => 'yealink', 'label' => 'Yealink T31P', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t31g' => ['vendor' => 'yealink', 'label' => 'Yealink T31G', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t31w' => ['vendor' => 'yealink', 'label' => 'Yealink T31W', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t33p' => ['vendor' => 'yealink', 'label' => 'Yealink T33P', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t33g' => ['vendor' => 'yealink', 'label' => 'Yealink T33G', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t34w' => ['vendor' => 'yealink', 'label' => 'Yealink T34W', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t40g' => ['vendor' => 'yealink', 'label' => 'Yealink T40G', 'keys' => 3, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t41s' => ['vendor' => 'yealink', 'label' => 'Yealink T41S', 'keys' => 15, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t42s' => ['vendor' => 'yealink', 'label' => 'Yealink T42S', 'keys' => 15, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t42u' => ['vendor' => 'yealink', 'label' => 'Yealink T42U', 'keys' => 15, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t43u' => ['vendor' => 'yealink', 'label' => 'Yealink T43U', 'keys' => 21, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t44u' => ['vendor' => 'yealink', 'label' => 'Yealink T44U', 'keys' => 21, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t44w' => ['vendor' => 'yealink', 'label' => 'Yealink T44W', 'keys' => 21, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t46s' => ['vendor' => 'yealink', 'label' => 'Yealink T46S', 'keys' => 27, 'exp_keys' => 60, 'exp_max' => 6],
        'yealink-t46u' => ['vendor' => 'yealink', 'label' => 'Yealink T46U', 'keys' => 27, 'exp_keys' => 60, 'exp_max' => 3],
        'yealink-t48s' => ['vendor' => 'yealink', 'label' => 'Yealink T48S', 'keys' => 29, 'exp_keys' => 60, 'exp_max' => 6],
        'yealink-t48u' => ['vendor' => 'yealink', 'label' => 'Yealink T48U', 'keys' => 29, 'exp_keys' => 60, 'exp_max' => 3],
        'yealink-t53' => ['vendor' => 'yealink', 'label' => 'Yealink T53', 'keys' => 21, 'exp_keys' => 60, 'exp_max' => 3],
        'yealink-t53w' => ['vendor' => 'yealink', 'label' => 'Yealink T53W', 'keys' => 21, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-t54w' => ['vendor' => 'yealink', 'label' => 'Yealink T54W', 'keys' => 27, 'exp_keys' => 60, 'exp_max' => 3],
        'yealink-t57w' => ['vendor' => 'yealink', 'label' => 'Yealink T57W', 'keys' => 29, 'exp_keys' => 60, 'exp_max' => 3],
        'yealink-t58a' => ['vendor' => 'yealink', 'label' => 'Yealink T58A', 'keys' => 27, 'exp_keys' => 60, 'exp_max' => 3],
        'yealink-t58w' => ['vendor' => 'yealink', 'label' => 'Yealink T58W', 'keys' => 27, 'exp_keys' => 60, 'exp_max' => 3],
        'yealink-t73u' => ['vendor' => 'yealink', 'label' => 'Yealink T73U', 'keys' => 40, 'exp_keys' => 78, 'exp_max' => 3],
        'yealink-t73w' => ['vendor' => 'yealink', 'label' => 'Yealink T73W', 'keys' => 40, 'exp_keys' => 78, 'exp_max' => 3],
        'yealink-t74u' => ['vendor' => 'yealink', 'label' => 'Yealink T74U', 'keys' => 48, 'exp_keys' => 78, 'exp_max' => 3],
        'yealink-t74w' => ['vendor' => 'yealink', 'label' => 'Yealink T74W', 'keys' => 48, 'exp_keys' => 78, 'exp_max' => 3],
        'yealink-t77u' => ['vendor' => 'yealink', 'label' => 'Yealink T77U', 'keys' => 84, 'exp_keys' => 78, 'exp_max' => 3],
        'yealink-ax83h' => ['vendor' => 'yealink', 'label' => 'Yealink AX83H (Wi-Fi)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-w60b' => ['vendor' => 'yealink', 'label' => 'Yealink W60B (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-w70b' => ['vendor' => 'yealink', 'label' => 'Yealink W70B (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-w80b' => ['vendor' => 'yealink', 'label' => 'Yealink W80B (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-w90b' => ['vendor' => 'yealink', 'label' => 'Yealink W90B (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-cp920' => ['vendor' => 'yealink', 'label' => 'Yealink CP920', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-cp925' => ['vendor' => 'yealink', 'label' => 'Yealink CP925', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-cp960' => ['vendor' => 'yealink', 'label' => 'Yealink CP960', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'yealink-cp965' => ['vendor' => 'yealink', 'label' => 'Yealink CP965', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        // Grandstream (key counts: GrandstreamKeys)
        'grandstream-grp2612' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2612', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp1610' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP1610', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp1610p' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP1610P', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp1615' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP1615', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp1620' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP1620', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp1625' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP1625', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp1628' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP1628', 'keys' => 10, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp1630' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP1630', 'keys' => 11, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp1760' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP1760', 'keys' => 24, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp1780' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP1780', 'keys' => 32, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp1782' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP1782', 'keys' => 32, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp2130' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP2130', 'keys' => 20, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp2135' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP2135', 'keys' => 32, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp2140' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP2140', 'keys' => 16, 'exp_keys' => 40, 'exp_max' => 4],
        'grandstream-gxp2160' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP2160', 'keys' => 48, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxp2170' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXP2170', 'keys' => 48, 'exp_keys' => 40, 'exp_max' => 4],
        'grandstream-grp2601' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2601', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2602' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2602', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2603' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2603', 'keys' => 12, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2604' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2604', 'keys' => 22, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2610' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2610', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2610p' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2610P', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2611g' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2611G', 'keys' => 12, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2612g' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2612G', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2612p' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2612P', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2612w' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2612W', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2613' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2613', 'keys' => 24, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2613w' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2613W', 'keys' => 24, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2614' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2614', 'keys' => 40, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2615' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2615', 'keys' => 40, 'exp_keys' => 40, 'exp_max' => 4],
        'grandstream-grp2616' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2616', 'keys' => 48, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2624' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2624', 'keys' => 32, 'exp_keys' => 40, 'exp_max' => 4],
        'grandstream-grp2624pro' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2624 Pro', 'keys' => 32, 'exp_keys' => 40, 'exp_max' => 4],
        'grandstream-grp2634' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2634', 'keys' => 42, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2636' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2636', 'keys' => 72, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-grp2650' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2650', 'keys' => 56, 'exp_keys' => 40, 'exp_max' => 4],
        'grandstream-grp2670' => ['vendor' => 'grandstream', 'label' => 'Grandstream GRP2670', 'keys' => 48, 'exp_keys' => 40, 'exp_max' => 4],
        'grandstream-ghp610' => ['vendor' => 'grandstream', 'label' => 'Grandstream GHP610 (hotel)', 'keys' => 13, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-ghp611' => ['vendor' => 'grandstream', 'label' => 'Grandstream GHP611 (hotel)', 'keys' => 13, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-ghp620' => ['vendor' => 'grandstream', 'label' => 'Grandstream GHP620 (hotel)', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-ghp621' => ['vendor' => 'grandstream', 'label' => 'Grandstream GHP621 (hotel)', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-ghp621w' => ['vendor' => 'grandstream', 'label' => 'Grandstream GHP621W (hotel)', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-ghp630' => ['vendor' => 'grandstream', 'label' => 'Grandstream GHP630 (hotel)', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-ghp630w' => ['vendor' => 'grandstream', 'label' => 'Grandstream GHP630W (hotel)', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-ghp631' => ['vendor' => 'grandstream', 'label' => 'Grandstream GHP631 (hotel)', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-ghp631w' => ['vendor' => 'grandstream', 'label' => 'Grandstream GHP631W (hotel)', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-wp810' => ['vendor' => 'grandstream', 'label' => 'Grandstream WP810 (Wi-Fi)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-wp816' => ['vendor' => 'grandstream', 'label' => 'Grandstream WP816 (Wi-Fi)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-wp820' => ['vendor' => 'grandstream', 'label' => 'Grandstream WP820 (Wi-Fi)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-wp822' => ['vendor' => 'grandstream', 'label' => 'Grandstream WP822 (Wi-Fi)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-wp825' => ['vendor' => 'grandstream', 'label' => 'Grandstream WP825 (Wi-Fi)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-wp826' => ['vendor' => 'grandstream', 'label' => 'Grandstream WP826 (Wi-Fi)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-wp836' => ['vendor' => 'grandstream', 'label' => 'Grandstream WP836 (Wi-Fi)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-wp856' => ['vendor' => 'grandstream', 'label' => 'Grandstream WP856 (Wi-Fi)', 'keys' => 160, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-dp750' => ['vendor' => 'grandstream', 'label' => 'Grandstream DP750 (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-dp752' => ['vendor' => 'grandstream', 'label' => 'Grandstream DP752 (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-dp755' => ['vendor' => 'grandstream', 'label' => 'Grandstream DP755 (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gac2500' => ['vendor' => 'grandstream', 'label' => 'Grandstream GAC2500', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gac2570' => ['vendor' => 'grandstream', 'label' => 'Grandstream GAC2570', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxv3350' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXV3350', 'keys' => 160, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxv3370' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXV3370', 'keys' => 160, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxv3380' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXV3380', 'keys' => 160, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxv3450' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXV3450', 'keys' => 160, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxv3470' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXV3470', 'keys' => 160, 'exp_keys' => 0, 'exp_max' => 0],
        'grandstream-gxv3480' => ['vendor' => 'grandstream', 'label' => 'Grandstream GXV3480', 'keys' => 160, 'exp_keys' => 0, 'exp_max' => 0],
        // Fanvil (V-series, X30x, XU/X-V2, X7/X210, classic X, H-series hotel, W-series Wi-Fi;
        // expansion modules EX20/EX30/EM60 left out until verified on hardware)
        'fanvil-v61g' => ['vendor' => 'fanvil', 'label' => 'Fanvil V61G', 'keys' => 12, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v61w' => ['vendor' => 'fanvil', 'label' => 'Fanvil V61W', 'keys' => 12, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v62' => ['vendor' => 'fanvil', 'label' => 'Fanvil V62', 'keys' => 15, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v62g' => ['vendor' => 'fanvil', 'label' => 'Fanvil V62G', 'keys' => 21, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v62w' => ['vendor' => 'fanvil', 'label' => 'Fanvil V62W', 'keys' => 21, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v62pro' => ['vendor' => 'fanvil', 'label' => 'Fanvil V62 Pro', 'keys' => 21, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v63' => ['vendor' => 'fanvil', 'label' => 'Fanvil V63', 'keys' => 21, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v64' => ['vendor' => 'fanvil', 'label' => 'Fanvil V64', 'keys' => 21, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v65' => ['vendor' => 'fanvil', 'label' => 'Fanvil V65', 'keys' => 45, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v66' => ['vendor' => 'fanvil', 'label' => 'Fanvil V66', 'keys' => 116, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v66pro' => ['vendor' => 'fanvil', 'label' => 'Fanvil V66 Pro', 'keys' => 116, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-v67' => ['vendor' => 'fanvil', 'label' => 'Fanvil V67', 'keys' => 116, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x301' => ['vendor' => 'fanvil', 'label' => 'Fanvil X301', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x301p' => ['vendor' => 'fanvil', 'label' => 'Fanvil X301P', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x301g' => ['vendor' => 'fanvil', 'label' => 'Fanvil X301G', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x301w' => ['vendor' => 'fanvil', 'label' => 'Fanvil X301W', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x303' => ['vendor' => 'fanvil', 'label' => 'Fanvil X303', 'keys' => 3, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x303p' => ['vendor' => 'fanvil', 'label' => 'Fanvil X303P', 'keys' => 3, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x303g' => ['vendor' => 'fanvil', 'label' => 'Fanvil X303G', 'keys' => 3, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x303w' => ['vendor' => 'fanvil', 'label' => 'Fanvil X303W', 'keys' => 3, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x1s' => ['vendor' => 'fanvil', 'label' => 'Fanvil X1S', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x1sp' => ['vendor' => 'fanvil', 'label' => 'Fanvil X1SP', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x1sg' => ['vendor' => 'fanvil', 'label' => 'Fanvil X1SG', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x3s' => ['vendor' => 'fanvil', 'label' => 'Fanvil X3S', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x3sp' => ['vendor' => 'fanvil', 'label' => 'Fanvil X3SP', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x3sg' => ['vendor' => 'fanvil', 'label' => 'Fanvil X3SG', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x3g' => ['vendor' => 'fanvil', 'label' => 'Fanvil X3G', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x3u' => ['vendor' => 'fanvil', 'label' => 'Fanvil X3U', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x3upro' => ['vendor' => 'fanvil', 'label' => 'Fanvil X3U Pro', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x4' => ['vendor' => 'fanvil', 'label' => 'Fanvil X4', 'keys' => 30, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x4g' => ['vendor' => 'fanvil', 'label' => 'Fanvil X4G', 'keys' => 30, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x4u' => ['vendor' => 'fanvil', 'label' => 'Fanvil X4U', 'keys' => 33, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x4uv2' => ['vendor' => 'fanvil', 'label' => 'Fanvil X4U V2', 'keys' => 33, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x5s' => ['vendor' => 'fanvil', 'label' => 'Fanvil X5S', 'keys' => 40, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x5u' => ['vendor' => 'fanvil', 'label' => 'Fanvil X5U', 'keys' => 48, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x5uv2' => ['vendor' => 'fanvil', 'label' => 'Fanvil X5U V2', 'keys' => 34, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x6' => ['vendor' => 'fanvil', 'label' => 'Fanvil X6', 'keys' => 60, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x6u' => ['vendor' => 'fanvil', 'label' => 'Fanvil X6U', 'keys' => 65, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x6uv2' => ['vendor' => 'fanvil', 'label' => 'Fanvil X6U V2', 'keys' => 65, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x7' => ['vendor' => 'fanvil', 'label' => 'Fanvil X7', 'keys' => 127, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x7c' => ['vendor' => 'fanvil', 'label' => 'Fanvil X7C', 'keys' => 60, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x7a' => ['vendor' => 'fanvil', 'label' => 'Fanvil X7A', 'keys' => 112, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x210' => ['vendor' => 'fanvil', 'label' => 'Fanvil X210', 'keys' => 106, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-x210i' => ['vendor' => 'fanvil', 'label' => 'Fanvil X210i', 'keys' => 106, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-h2u' => ['vendor' => 'fanvil', 'label' => 'Fanvil H2U (hotel)', 'keys' => 10, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-h2uv2' => ['vendor' => 'fanvil', 'label' => 'Fanvil H2U V2 (hotel)', 'keys' => 10, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-h3' => ['vendor' => 'fanvil', 'label' => 'Fanvil H3 (hotel)', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-h3w' => ['vendor' => 'fanvil', 'label' => 'Fanvil H3W (hotel)', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-h5' => ['vendor' => 'fanvil', 'label' => 'Fanvil H5 (hotel)', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-h5w' => ['vendor' => 'fanvil', 'label' => 'Fanvil H5W (hotel)', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-w610w' => ['vendor' => 'fanvil', 'label' => 'Fanvil W610W (Wi-Fi)', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-w611w' => ['vendor' => 'fanvil', 'label' => 'Fanvil W611W (Wi-Fi)', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        'fanvil-w620w' => ['vendor' => 'fanvil', 'label' => 'Fanvil W620W (Wi-Fi)', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        // Snom (D7 module: 18 keys, numbered after the phone's keys)
        'snom-d120' => ['vendor' => 'snom', 'label' => 'Snom D120', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-d140' => ['vendor' => 'snom', 'label' => 'Snom D140', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-d150' => ['vendor' => 'snom', 'label' => 'Snom D150', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-d305' => ['vendor' => 'snom', 'label' => 'Snom D305', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-d315' => ['vendor' => 'snom', 'label' => 'Snom D315', 'keys' => 5, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-d335' => ['vendor' => 'snom', 'label' => 'Snom D335', 'keys' => 32, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d345' => ['vendor' => 'snom', 'label' => 'Snom D345', 'keys' => 12, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d375' => ['vendor' => 'snom', 'label' => 'Snom D375', 'keys' => 12, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d385' => ['vendor' => 'snom', 'label' => 'Snom D385', 'keys' => 12, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d712' => ['vendor' => 'snom', 'label' => 'Snom D712', 'keys' => 5, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d713' => ['vendor' => 'snom', 'label' => 'Snom D713', 'keys' => 4, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d715' => ['vendor' => 'snom', 'label' => 'Snom D715', 'keys' => 5, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d717' => ['vendor' => 'snom', 'label' => 'Snom D717', 'keys' => 3, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d725' => ['vendor' => 'snom', 'label' => 'Snom D725', 'keys' => 18, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d735' => ['vendor' => 'snom', 'label' => 'Snom D735', 'keys' => 32, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d745' => ['vendor' => 'snom', 'label' => 'Snom D745', 'keys' => 8, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d765' => ['vendor' => 'snom', 'label' => 'Snom D765', 'keys' => 16, 'exp_keys' => 18, 'exp_max' => 3],
        'snom-d785' => ['vendor' => 'snom', 'label' => 'Snom D785', 'keys' => 24, 'exp_keys' => 18, 'exp_max' => 3],
        // D8xx series (multi-page keys). D8C module numbering is not confirmed, so none is written.
        'snom-d812' => ['vendor' => 'snom', 'label' => 'Snom D812', 'keys' => 32, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-d815' => ['vendor' => 'snom', 'label' => 'Snom D815', 'keys' => 32, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-d862' => ['vendor' => 'snom', 'label' => 'Snom D862', 'keys' => 32, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-d865' => ['vendor' => 'snom', 'label' => 'Snom D865', 'keys' => 40, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-d892' => ['vendor' => 'snom', 'label' => 'Snom D892', 'keys' => 40, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-d895' => ['vendor' => 'snom', 'label' => 'Snom D895', 'keys' => 40, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-m400' => ['vendor' => 'snom', 'label' => 'Snom M400 (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-m700' => ['vendor' => 'snom', 'label' => 'Snom M700 (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-m900' => ['vendor' => 'snom', 'label' => 'Snom M900 (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-c520' => ['vendor' => 'snom', 'label' => 'Snom C520', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'snom-c620' => ['vendor' => 'snom', 'label' => 'Snom C620', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        // Cisco SPA (Linksys-style XML; SPA500S: 32 keys per module)
        'cisco-spa303' => ['vendor' => 'cisco', 'label' => 'Cisco SPA303', 'keys' => 3, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-spa501g' => ['vendor' => 'cisco', 'label' => 'Cisco SPA501G', 'keys' => 8, 'exp_keys' => 32, 'exp_max' => 2],
        'cisco-spa502g' => ['vendor' => 'cisco', 'label' => 'Cisco SPA502G', 'keys' => 1, 'exp_keys' => 32, 'exp_max' => 2],
        'cisco-spa504g' => ['vendor' => 'cisco', 'label' => 'Cisco SPA504G', 'keys' => 4, 'exp_keys' => 32, 'exp_max' => 2],
        'cisco-spa508g' => ['vendor' => 'cisco', 'label' => 'Cisco SPA508G', 'keys' => 8, 'exp_keys' => 32, 'exp_max' => 2],
        'cisco-spa509g' => ['vendor' => 'cisco', 'label' => 'Cisco SPA509G', 'keys' => 12, 'exp_keys' => 32, 'exp_max' => 2],
        'cisco-spa512g' => ['vendor' => 'cisco', 'label' => 'Cisco SPA512G', 'keys' => 1, 'exp_keys' => 32, 'exp_max' => 2],
        'cisco-spa514g' => ['vendor' => 'cisco', 'label' => 'Cisco SPA514G', 'keys' => 4, 'exp_keys' => 32, 'exp_max' => 2],
        'cisco-spa525g' => ['vendor' => 'cisco', 'label' => 'Cisco SPA525G2', 'keys' => 5, 'exp_keys' => 32, 'exp_max' => 2],
        // Cisco CallManager-series phones running Cisco's SIP firmware (the "enterprise"
        // 7900/8800 sets, not the SPA/Linksys line above). Their keys are the programmable
        // line keys the SEP<MAC>.cnf.xml file defines; see CiscoCallManagerTemplate.
        // Key counts are the programmable line keys per Cisco's data sheets: 2 on the 7941G/7942G,
        // 4 on the 7945G (Cisco's own user guide describes 1-2 lines depending on the call
        // appearance setting, 4 key slots), 6 on the 7961G/7962G/7965G, 8 on the 7975G, 5 on
        // every 8800 model here. Expansion modules are NOT written: the 8800 KEM needs a
        // <deviceType> per module part number (CP-8800-Audio/Video, BEKEM) and a wrong one is
        // rejected by the phone, so it is left out until it can be tested on real hardware.
        'cisco-cm-7941g' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 7941G', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-7942g' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 7942G', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-7945g' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 7945G', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-7961g' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 7961G', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-7962g' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 7962G', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-7965g' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 7965G', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-7975g' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 7975G', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-7841' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 7841', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-8841' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 8841', 'keys' => 5, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-8851' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 8851', 'keys' => 5, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-8861' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 8861', 'keys' => 5, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-cm-8865' => ['vendor' => 'cisco-cm', 'label' => 'Cisco 8865', 'keys' => 5, 'exp_keys' => 0, 'exp_max' => 0],
        // Cisco Multiplatform (MPP / 3PCC) firmware: the same hardware as the CallManager entries above,
        // with Cisco's firmware for third-party SIP platforms (CiscoMppTemplate). Line keys as on Cisco's
        // data sheets and Cisco's MPP sample profile (Extension_1_..10_ on the 8800); key expansion
        // modules: 6851 one, 8851 two, 8861/8865 three; 28 keys each (14 x 2 pages, the dual-screen
        // module; the single-screen module's keys 29-36 stay unconfigured).
        'cisco-mpp-6821' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 6821 MPP', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-6841' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 6841 MPP', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-6851' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 6851 MPP', 'keys' => 4, 'exp_keys' => 28, 'exp_max' => 1],
        'cisco-mpp-6861' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 6861 MPP', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-6871' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 6871 MPP', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-7811' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 7811 MPP', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-7821' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 7821 MPP', 'keys' => 2, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-7841' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 7841 MPP', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-7861' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 7861 MPP', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-7832' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 7832 MPP', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-8811' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 8811 MPP', 'keys' => 10, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-8841' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 8841 MPP', 'keys' => 10, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-8845' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 8845 MPP', 'keys' => 10, 'exp_keys' => 0, 'exp_max' => 0],
        'cisco-mpp-8851' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 8851 MPP', 'keys' => 10, 'exp_keys' => 28, 'exp_max' => 2],
        'cisco-mpp-8861' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 8861 MPP', 'keys' => 10, 'exp_keys' => 28, 'exp_max' => 3],
        'cisco-mpp-8865' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 8865 MPP', 'keys' => 10, 'exp_keys' => 28, 'exp_max' => 3],
        'cisco-mpp-8832' => ['vendor' => 'cisco-mpp', 'label' => 'Cisco 8832 MPP', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        // Poly (VVX Color Expansion Module: 28 keys x 3 pages, numbered after the phone's keys)
        'poly-vvx250' => ['vendor' => 'poly', 'label' => 'Poly VVX 250', 'keys' => 4, 'exp_keys' => 0, 'exp_max' => 0],
        'poly-vvx350' => ['vendor' => 'poly', 'label' => 'Poly VVX 350', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
        'poly-vvx450' => ['vendor' => 'poly', 'label' => 'Poly VVX 450', 'keys' => 12, 'exp_keys' => 84, 'exp_max' => 3],
        'poly-edge-e350' => ['vendor' => 'poly', 'label' => 'Poly Edge E350', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        'poly-edge-e450' => ['vendor' => 'poly', 'label' => 'Poly Edge E450', 'keys' => 12, 'exp_keys' => 0, 'exp_max' => 0],
        'poly-edge-e550' => ['vendor' => 'poly', 'label' => 'Poly Edge E550', 'keys' => 16, 'exp_keys' => 0, 'exp_max' => 0],
        // NEC DT700 / DT800 / DT900 with SIP firmware (keys not written)
        'nec-dt710' => ['vendor' => 'nec', 'label' => 'NEC DT710', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'nec-dt730' => ['vendor' => 'nec', 'label' => 'NEC DT730', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'nec-dt750' => ['vendor' => 'nec', 'label' => 'NEC DT750', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'nec-dt820' => ['vendor' => 'nec', 'label' => 'NEC DT820', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'nec-dt830' => ['vendor' => 'nec', 'label' => 'NEC DT830', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'nec-dt920' => ['vendor' => 'nec', 'label' => 'NEC DT920', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'nec-dt930' => ['vendor' => 'nec', 'label' => 'NEC DT930', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        // Gigaset PRO (N-series DECT bases & Maxwell desk phones)
        'gigaset-n510' => ['vendor' => 'gigaset', 'label' => 'Gigaset N510 IP PRO (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'gigaset-n670' => ['vendor' => 'gigaset', 'label' => 'Gigaset N670 IP PRO (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'gigaset-n720' => ['vendor' => 'gigaset', 'label' => 'Gigaset N720 IP PRO (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'gigaset-n870' => ['vendor' => 'gigaset', 'label' => 'Gigaset N870 IP PRO (DECT)', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'gigaset-maxwell-basic' => ['vendor' => 'gigaset', 'label' => 'Gigaset Maxwell Basic', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'gigaset-maxwell-2' => ['vendor' => 'gigaset', 'label' => 'Gigaset Maxwell 2', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        'gigaset-maxwell-3' => ['vendor' => 'gigaset', 'label' => 'Gigaset Maxwell 3', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        'gigaset-maxwell-4' => ['vendor' => 'gigaset', 'label' => 'Gigaset Maxwell 4', 'keys' => 8, 'exp_keys' => 0, 'exp_max' => 0],
        'gigaset-maxwell-10' => ['vendor' => 'gigaset', 'label' => 'Gigaset Maxwell 10', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'gigaset-c530ip' => ['vendor' => 'gigaset', 'label' => 'Gigaset C530 IP', 'keys' => 0, 'exp_keys' => 0, 'exp_max' => 0],
        'gigaset-dx800a' => ['vendor' => 'gigaset', 'label' => 'Gigaset DX800A', 'keys' => 6, 'exp_keys' => 0, 'exp_max' => 0],
    ];

    public const VENDORS = [
        'yealink' => 'Yealink', 'grandstream' => 'Grandstream', 'fanvil' => 'Fanvil',
        'snom' => 'Snom', 'cisco' => 'Cisco SPA', 'cisco-cm' => 'Cisco (CallManager)', 'cisco-mpp' => 'Cisco MPP (3PCC)',
        'poly' => 'Poly', 'nec' => 'NEC', 'gigaset' => 'Gigaset',
    ];

    /**
     * MAC prefixes (OUI) per vendor, for phones that ask without a useful User-Agent.
     *
     * 'cisco-cm' is deliberately absent: Cisco's prefixes cover routers, switches and
     * access points as well as phones, so a prefix cannot tell a 7962 from a Catalyst.
     * A CallManager phone is identified by the SEP<MAC>.cnf.xml file it asks for or by
     * the model picked on the page, never by its MAC alone. (The network discovery
     * engine filters by this table, which is the other reason it stays out: it would
     * fill the discovered-phones list with the switches in the rack.)
     */
    private const OUI = [
        'yealink' => ['001565', '805ec0', '249ad8', '44dbd2', '805e0c', 'c4fc22'],
        'grandstream' => ['000b82', 'c074ad', 'ec74d7'],
        'fanvil' => ['0c383e'],
        'snom' => ['000413'],
        'poly' => ['0004f2', '64167f', '482567'],
        'nec' => ['0060b9'],
        'gigaset' => ['002104', '581626', '7c2f80'],
    ];

    /**
     * SIP accounts (identities) a model registers, from the vendors' data sheets; a model not
     * listed has one. Multi-account phones and DECT base stations/managers (Yealink W60B–W90B,
     * Snom M400–M900, Gigaset N510–N870, Grandstream DP755) accept accounts 2..N directly on
     * the phone (pbx_phone_accounts) as well as device-only extensions on DSS "line" keys.
     * Grandstream DP750/DP752 keep server settings in a separate profile and remain single-account.
     */
    private const ACCOUNTS = [
        'yealink-t19pe2' => 1, 'yealink-t21p' => 2, 'yealink-t21pe2' => 2, 'yealink-t23g' => 3, 'yealink-t27g' => 6,
        'yealink-t29g' => 16, 'yealink-t30' => 1, 'yealink-t30p' => 1, 'yealink-t31' => 2,
        'yealink-t31p' => 2, 'yealink-t31g' => 2, 'yealink-t31w' => 2, 'yealink-t33p' => 4,
        'yealink-t33g' => 4, 'yealink-t34w' => 4, 'yealink-t40g' => 3, 'yealink-t41s' => 6,
        'yealink-t42s' => 12, 'yealink-t42u' => 12, 'yealink-t43u' => 12, 'yealink-t44u' => 12,
        'yealink-t44w' => 12, 'yealink-t46s' => 16, 'yealink-t46u' => 16, 'yealink-t48s' => 16,
        'yealink-t48u' => 16, 'yealink-t53' => 12, 'yealink-t53w' => 12, 'yealink-t54w' => 16,
        'yealink-t57w' => 16, 'yealink-t58a' => 16, 'yealink-t58w' => 16,
        'yealink-t73u' => 12, 'yealink-t73w' => 12, 'yealink-t74u' => 16, 'yealink-t74w' => 16, 'yealink-t77u' => 16,
        'yealink-ax83h' => 4,
        'yealink-w60b' => 8, 'yealink-w70b' => 10, 'yealink-w80b' => 100, 'yealink-w90b' => 250,
        'grandstream-gxp1610' => 1, 'grandstream-gxp1615' => 1, 'grandstream-gxp1620' => 2,
        'grandstream-gxp1625' => 2, 'grandstream-gxp1628' => 2, 'grandstream-gxp1630' => 3,
        'grandstream-gxp1760' => 3, 'grandstream-gxp1780' => 4, 'grandstream-gxp1782' => 4,
        'grandstream-gxp2130' => 3, 'grandstream-gxp2135' => 4, 'grandstream-gxp2140' => 4,
        'grandstream-gxp2160' => 6, 'grandstream-gxp2170' => 6, 'grandstream-grp2601' => 2,
        'grandstream-grp2602' => 4, 'grandstream-grp2603' => 6, 'grandstream-grp2604' => 6,
        'grandstream-grp2612' => 4, 'grandstream-grp2613' => 4, 'grandstream-grp2614' => 12,
        'grandstream-grp2615' => 16, 'grandstream-grp2616' => 16, 'grandstream-grp2624' => 12,
        'grandstream-grp2634' => 12, 'grandstream-grp2636' => 16, 'grandstream-grp2650' => 16,
        'grandstream-grp2670' => 16, 'grandstream-wp810' => 2, 'grandstream-wp820' => 2,
        'grandstream-wp822' => 2, 'grandstream-wp825' => 2, 'grandstream-dp750' => 1,
        'grandstream-dp752' => 1, 'grandstream-dp755' => 20, 'grandstream-gac2500' => 4,
        'grandstream-gxv3350' => 16, 'grandstream-gxv3370' => 16, 'grandstream-gxv3380' => 16,
        'grandstream-grp2610' => 2, 'grandstream-grp2610p' => 2, 'grandstream-grp2611g' => 3,
        'grandstream-grp2612g' => 4, 'grandstream-grp2612p' => 4, 'grandstream-grp2612w' => 4,
        'grandstream-grp2613w' => 6, 'grandstream-grp2624pro' => 12, 'grandstream-gxp1610p' => 1,
        'grandstream-gxv3450' => 16, 'grandstream-gxv3470' => 16, 'grandstream-gxv3480' => 16,
        'grandstream-wp816' => 2, 'grandstream-wp826' => 3, 'grandstream-wp836' => 3,
        'grandstream-wp856' => 6, 'grandstream-gac2570' => 2, 'grandstream-ghp610' => 2,
        'grandstream-ghp611' => 2, 'grandstream-ghp620' => 2, 'grandstream-ghp621' => 2,
        'grandstream-ghp621w' => 2, 'grandstream-ghp630' => 2, 'grandstream-ghp630w' => 2,
        'grandstream-ghp631' => 2, 'grandstream-ghp631w' => 2,
        'snom-d120' => 2, 'snom-d140' => 2, 'snom-d150' => 2, 'snom-d305' => 4,
        'snom-d315' => 4, 'snom-d335' => 12, 'snom-d345' => 12, 'snom-d375' => 12,
        'snom-d385' => 12, 'snom-d712' => 4, 'snom-d713' => 4, 'snom-d715' => 4,
        'snom-d717' => 6, 'snom-d725' => 12, 'snom-d735' => 12, 'snom-d745' => 12,
        'snom-d765' => 12, 'snom-d785' => 12, 'snom-d812' => 8, 'snom-d815' => 8,
        'snom-d862' => 12, 'snom-d865' => 12, 'snom-d892' => 12, 'snom-d895' => 12,
        'snom-m400' => 20, 'snom-m700' => 40, 'snom-m900' => 100, 'snom-c520' => 3, 'snom-c620' => 3,
        'gigaset-n510' => 6, 'gigaset-n670' => 20, 'gigaset-n720' => 30, 'gigaset-n870' => 60,
        'gigaset-maxwell-basic' => 4, 'gigaset-maxwell-2' => 6, 'gigaset-maxwell-3' => 6,
        'gigaset-maxwell-4' => 6, 'gigaset-maxwell-10' => 12, 'gigaset-c530ip' => 6, 'gigaset-dx800a' => 6,
        'cisco-mpp-6821' => 2, 'cisco-mpp-6841' => 4, 'cisco-mpp-6851' => 4, 'cisco-mpp-6861' => 4, 'cisco-mpp-6871' => 6, 'cisco-mpp-7811' => 1, 'cisco-mpp-7821' => 2, 'cisco-mpp-7841' => 4, 'cisco-mpp-7861' => 16, 'cisco-mpp-7832' => 1, 'cisco-mpp-8811' => 10, 'cisco-mpp-8841' => 10, 'cisco-mpp-8845' => 10, 'cisco-mpp-8851' => 10, 'cisco-mpp-8861' => 10, 'cisco-mpp-8865' => 10, 'cisco-mpp-8832' => 1,
        'fanvil-v61g' => 4, 'fanvil-v61w' => 4, 'fanvil-v62' => 6, 'fanvil-v62g' => 12, 'fanvil-v62w' => 12, 'fanvil-v62pro' => 12,
        'fanvil-v63' => 8, 'fanvil-v64' => 12, 'fanvil-v65' => 20, 'fanvil-v66' => 20, 'fanvil-v66pro' => 20, 'fanvil-v67' => 20,
        'fanvil-x301' => 2, 'fanvil-x301p' => 2, 'fanvil-x301g' => 2, 'fanvil-x301w' => 2,
        'fanvil-x303' => 4, 'fanvil-x303p' => 4, 'fanvil-x303g' => 4, 'fanvil-x303w' => 4,
        'fanvil-x1s' => 2, 'fanvil-x1sp' => 2, 'fanvil-x1sg' => 2,
        'fanvil-x3s' => 2, 'fanvil-x3sp' => 2, 'fanvil-x3sg' => 2, 'fanvil-x3g' => 2,
        'fanvil-x3u' => 6, 'fanvil-x3upro' => 6, 'fanvil-x4' => 4, 'fanvil-x4g' => 4,
        'fanvil-x4u' => 12, 'fanvil-x4uv2' => 12, 'fanvil-x5s' => 6, 'fanvil-x5u' => 16, 'fanvil-x5uv2' => 16,
        'fanvil-x6' => 6, 'fanvil-x6u' => 20, 'fanvil-x6uv2' => 20,
        'fanvil-x7' => 20, 'fanvil-x7c' => 20, 'fanvil-x7a' => 20, 'fanvil-x210' => 20, 'fanvil-x210i' => 20,
        'fanvil-h2u' => 2, 'fanvil-h2uv2' => 2, 'fanvil-h3' => 2, 'fanvil-h3w' => 2, 'fanvil-h5' => 2, 'fanvil-h5w' => 2,
        'fanvil-w610w' => 4, 'fanvil-w611w' => 4, 'fanvil-w620w' => 4,
    ];

    /**
     * Models whose SIP stack freezes when a REGISTER 200 OK lists more than one
     * Contact (measured on NEC DT820 firmware 4.3.36.18: the ephemeral UDP source
     * port changes on reboot, rewrite_contact creates a second binding, and the
     * phone hangs until a hardware watchdog reset). Keeping their SIP AOR at
     * max_contacts=1 with remove_existing=yes evicts the stale binding on reboot
     * without affecting WebRTC or mobile AORs.
     */
    private const SINGLE_SIP_CONTACT_MODELS = [
        'nec-dt820' => true,
        'nec-dt830' => true,
        'nec-dt920' => true,
        'nec-dt930' => true,
    ];

    public static function requiresSingleSipContact(string $model): bool
    {
        return isset(self::SINGLE_SIP_CONTACT_MODELS[$model]);
    }

    public static function accountCount(string $model): int
    {
        return self::ACCOUNTS[$model] ?? 1;
    }

    /** True when the model is a DECT base station or multi-cell DECT manager. */
    public static function isDect(string $model): bool
    {
        return preg_match('/^(?:yealink-w\d+b|snom-m\d+|gigaset-n\d+|grandstream-dp\d+)$/D', $model) === 1;
    }

    /** @return array<string, int> model key => max SIP accounts */
    public static function accountCapacities(): array
    {
        $out = [];
        foreach (array_keys(self::MODELS) as $key) {
            $out[$key] = self::accountCount($key);
        }
        return $out;
    }

    public static function get(string $model): ?array
    {
        return self::MODELS[$model] ?? null;
    }

    public static function vendorOf(string $model): string
    {
        return self::MODELS[$model]['vendor'] ?? '';
    }

    /** Number of key pages: the phone itself plus its expansion modules. */
    public static function pageCount(string $model): int
    {
        $m = self::get($model);
        return $m === null ? 0 : 1 + ($m['exp_keys'] > 0 ? $m['exp_max'] : 0);
    }

    /** Keys on page 0 (the phone) or on one expansion module page. */
    public static function keysOnPage(string $model, int $page): int
    {
        $m = self::get($model);
        if ($m === null || $page < 0 || $page >= self::pageCount($model)) {
            return 0;
        }
        return $page === 0 ? $m['keys'] : $m['exp_keys'];
    }

    /** Vendor of an unknown phone: its file/User-Agent first, the MAC prefix second ('' when unsure). */
    public static function guessVendor(string $mac, string $userAgent, string $file = ''): string
    {
        // Multiplatform first: its User-Agent also starts with Cisco-CP and a model number.
        if (
            ($file !== '' && preg_match('/^mpp[0-9a-fA-F]{12}\.xml$/i', $file))
            || preg_match('/Cisco[-\/ ]?CP-?\d{4}[A-Z]{0,3}-3PCC|Cisco.{0,40}MPP/i', $userAgent)
        ) {
            return 'cisco-mpp';
        }
        if (
            ($file !== '' && preg_match('/^SEP[0-9a-fA-F]{12}\.cnf\.xml$/i', $file))
            || preg_match('/Cisco-CP[ -]?(?:7841|79|88)/i', $userAgent)
        ) {
            return 'cisco-cm';
        }
        foreach (array_keys(self::VENDORS) as $vendor) {
            // At a word start: "nec" must not match "Connect".
            if (preg_match('/(?<![a-z])' . preg_quote($vendor, '/') . '/i', $userAgent)) {
                return $vendor;
            }
        }
        $prefix = substr(strtolower($mac), 0, 6);
        foreach (self::OUI as $vendor => $prefixes) {
            if (in_array($prefix, $prefixes, true)) {
                return $vendor;
            }
        }
        return '';
    }

    /** Lowercase 12-digit MAC, or '' when $raw is not a MAC (separators are dropped). */
    public static function normalizeMac(string $raw): string
    {
        $mac = strtolower((string) preg_replace('/[^0-9a-fA-F]/', '', $raw));
        return strlen($mac) === 12 && $mac !== '000000000000' && $mac !== 'ffffffffffff' ? $mac : '';
    }

    /** 001565aabbcc → 00:15:65:AA:BB:CC */
    public static function formatMac(string $mac): string
    {
        return strtoupper(implode(':', str_split($mac, 2)));
    }
}
