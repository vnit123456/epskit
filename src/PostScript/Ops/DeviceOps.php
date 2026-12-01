<?php

declare(strict_types=1);

namespace Epskit\PostScript\Ops;

use Epskit\PostScript\Interpreter;
use Epskit\PostScript\PsArray;
use Epskit\PostScript\PsName;
use Epskit\PostScript\PsNull;

/**
 * Device setup and output operators (PLRM 6 and 8.1). The device works in PostScript points (72 dpi,
 * origin at the lower left) because its output is PDF.
 */
final class DeviceOps
{
    public static function install(Interpreter $vm): void
    {
        $pd = $vm->pageDevice;
        $pd->vals = [
            'PageSize' => $vm->newArray([612.0, 792.0]),
            'HWResolution' => $vm->newArray([72.0, 72.0]),
            'ImagingBBox' => PsNull::get(),
            'Margins' => $vm->newArray([0, 0]),
            'PageOffset' => $vm->newArray([0, 0]),
            'Orientation' => 0,
            'NumCopies' => PsNull::get(),
            'ProcessColorModel' => PsName::lit('DeviceCMYK'),
            'SeparationColorNames' => $vm->newArray([]),
            'SeparationOrder' => $vm->newArray([]),
            'Separations' => false,
            'Policies' => $vm->newDict(4),
            'InputAttributes' => $vm->newDict(4),
            'OutputAttributes' => $vm->newDict(4),
            'Install' => $vm->newProc([]),
            'BeginPage' => $vm->newProc([PsName::exe('pop')]),
            'EndPage' => $vm->newProc([PsName::exe('exch'), PsName::exe('pop'), 2, PsName::exe('ne')]),
            'OutputDevice' => PsName::lit('epskit'),
            'MediaColor' => PsNull::get(),
            'MediaType' => PsNull::get(),
            'MediaWeight' => PsNull::get(),
            'ManualFeed' => false,
            'Duplex' => false,
            'Tumble' => false,
            'Collate' => false,
            'NegativePrint' => false,
            'MirrorPrint' => false,
            'UseCIEColor' => false,
            'TraySwitch' => false,
        ];

        $vm->op('showpage', static function () use ($vm): void {
            $vm->device->showPage();
            GraphicsOps::initGraphics($vm);
        });
        $vm->op('copypage', static function () use ($vm): void {
            $vm->device->showPage();
        });
        $vm->op('setpagedevice', static function () use ($vm): void {
            $req = $vm->popDict();
            foreach ($req->vals as $k => $v) {
                if ($v instanceof PsNull) {
                    continue; // null means "no change requested" for most keys
                }
                $vm->pageDevice->vals[$k] = $v;
            }
            GraphicsOps::initGraphics($vm);
        });
        $vm->op('currentpagedevice', static function () use ($vm): void {
            $d = $vm->newDict(count($vm->pageDevice->vals));
            $d->vals = $vm->pageDevice->vals;
            $vm->push($d);
        });
        $vm->op('nulldevice', static function (): void {
        });
    }

    /** @return array{float, float} */
    public static function pageSize(Interpreter $vm): array
    {
        $ps = $vm->pageDevice->vals['PageSize'] ?? null;
        if ($ps instanceof PsArray && $ps->len >= 2) {
            return [(float) $ps->get(0), (float) $ps->get(1)];
        }

        return [612.0, 792.0];
    }
}
