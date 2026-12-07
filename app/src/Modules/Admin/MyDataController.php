<?php
declare(strict_types=1);

namespace AryaHub\Modules\Admin;

use AryaHub\Http\ApiController;
use AryaHub\Http\Request;
use AryaHub\Http\Response;
use AryaHub\Http\Validator;

final class MyDataController extends ApiController
{
    public function __construct(private readonly MyData $data, private readonly UserDeletion $deletion) {}

    public function counts(Request $r): Response { return Response::json(['counts' => $this->data->counts($this->me($r)->userId)]); }

    public function export(Request $r): Response { return Response::json($this->data->export($this->me($r)->userId)); }

    public function delete(Request $r): Response
    {
        $in = Validator::validate($r->json(), ['password' => ['type' => 'string', 'required' => true, 'max' => 200], 'confirm' => ['type' => 'bool', 'required' => true]]);
        $this->deletion->deleteSelf($this->me($r), $in['password'], $in['confirm']);
        return Response::noContent();
    }
}
