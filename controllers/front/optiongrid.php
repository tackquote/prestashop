<?php

/**
 * Front controller: the size and color grid's requests, all POST.
 *
 * URL: index.php?fc=module&module=tackquotes&controller=optiongrid
 * `do` is grid (what to draw), check (price and check what is typed) or add (to the cart).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class TackQuotesOptionGridModuleFrontController extends ModuleFrontController
{
    public $ajax = true;

    public function postProcess()
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->answer(405, ['success' => false, 'code' => 'method']);
        }
        list($status, $body) = $this->module->answerOptionGrid(
            (string) Tools::getValue('do'),
            (int) Tools::getValue('product_id'),
            Tools::getValue('lines'),
            (string) Tools::getValue('token')
        );
        $this->answer($status, $body);
    }

    /**
     * @param int $status
     * @param array $body
     */
    private function answer($status, array $body)
    {
        // A cart made here is only remembered once the cookie is written, before any output.
        $this->context->cookie->write();
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($body);
        exit;
    }
}
