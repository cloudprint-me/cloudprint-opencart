<?php
declare(strict_types=1);

class ControllerExtensionModuleCloudprint extends Controller
{
    public function finish(): void
    {
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->addHeader('Referrer-Policy: no-referrer');
        $this->response->setOutput(<<<'HTML'
            <meta charset="utf-8"><title>CloudPrint · OpenCart</title><p>CloudPrint · OpenCart</p>
            <script>
            const dest = sessionStorage.getItem('cpoc-return');
            if (dest && new URL(dest).origin === location.origin) {
                sessionStorage.removeItem('cpoc-return');
                location.replace(dest);
            }
            </script>
            HTML);
    }
}
