<?php

namespace d3yii2\d3pop3\command;

use d3system\commands\D3CommandController;
use d3yii2\d3pop3\components\Action;
use d3yii2\d3imap\Exception;
use Yii;
use yii\console\Controller;
use d3yii2\d3pop3\components\ReadEmails;
use yii\console\ExitCode;


class D3Pop3Controller extends D3CommandController {

    /**
     * Read from po3 emails and save to table d3pop3_emails
     *
     * @param string|false $container email container class; all configured containers when omitted
     * @return int
     * @throws Exception
     */
    public function actionRead($container = false) {

        // Overlapping runs save the same message at once and deadlock (IREKINI-4H)
        $lockHandle = fopen(Yii::getAlias('@runtime/d3pop3-read.lock'), 'c');
        if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
            fclose($lockHandle);
            $this->out('Another d3pop3/read run is in progress, exiting');
            Yii::info('Skipped: another d3pop3/read run holds the lock', __METHOD__);
            return ExitCode::OK;
        }
        try {
            return $this->readContainers($container);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private function readContainers(string|false $container): int
    {
        $deletedRows = Action::clearOldRecords(2);
        $this->out('Deleted ' . $deletedRows . ' from table d3pop3_actions oldest as 2 hours');
        $error = false;
        if (!$container) {
            $eContainers = Yii::$app->getModule('D3Pop3')->EmailContainers;
        } else {
            $eContainers = [$container];
        }
        foreach ($eContainers as $containerClass) {
            $this->out('Container class:' . $containerClass);
            if (!class_exists($containerClass)) {
                $this->out('Can not found email container class:' . $containerClass);
                Yii::error('Can not found email container class:' . $containerClass);
                $error = true;
                continue;
            }
                
            $cc = new $containerClass;
            $error = $error || !ReadEmails::readImap($cc, $containerClass);
            
        }

        if ($error) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

}
