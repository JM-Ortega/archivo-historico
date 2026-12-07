<?php

/*
 * Derived from AtoM v2.10.2,
 * apps/qubit/modules/user/actions/passwordEditAction.class.php. The password
 * validator also rejects reusing the account's current password.
 *
 * This file is part of the Access to Memory (AtoM) software.
 *
 * Access to Memory (AtoM) is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Access to Memory (AtoM) is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY
 * or FITNESS FOR A PARTICULAR PURPOSE.  See the GNU General Public License
 * for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with Access to Memory (AtoM).  If not, see <http://www.gnu.org/licenses/>.
 */

class UserPasswordEditAction extends DefaultEditAction
{
    public static $NAMES = [
        'confirmPassword',
        'password',
    ];

    public function execute($request)
    {
        parent::execute($request);

        if ($request->isMethod('post')) {
            $this->form->bind($request->getPostParameters());

            if ($this->form->isValid()) {
                $this->processForm();
                $this->resource->save();
                $this->redirect([$this->resource, 'module' => 'user']);
            }
        }
    }

    protected function earlyExecute()
    {
        $this->form->getValidatorSchema()->setOption('allow_extra_fields', true);
        $this->form->getValidatorSchema()->setPreValidator(new sfValidatorSchemaCompare(
            'password',
            '==',
            'confirmPassword',
            [],
            ['invalid' => $this->context->i18n->__('Your password confirmation did not match your password.')]
        ));

        $this->resource = new QubitUser();
        if (isset($this->getRoute()->resource)) {
            $this->resource = $this->getRoute()->resource;
        }

        if (!$this->context->user->isAdministrator()
        && $this->resource->id != $this->context->user->getAttribute('user_id')) {
            QubitAcl::forwardToSecureAction();
        }
    }

    public function preventPasswordReuse($validator, $value)
    {
        if (0 === strlen(trim($value))) {
            return $value;
        }

        $salt = $this->resource->getSalt();
        $passwordHash = $this->resource->getPasswordHash();

        if (null !== $passwordHash && password_verify(sha1($salt.$value), $passwordHash)) {
            throw new sfValidatorError($validator, $this->context->i18n->__('La nueva contraseña debe ser diferente de la contraseña actual.'));
        }

        return $value;
    }

    protected function addField($name)
    {
        switch ($name) {
            case 'password':
                $this->form->setDefault('password', null);

                if (sfConfig::get('app_require_strong_passwords')) {
                    $passwordValidator = new QubitValidatorPassword(
                        [],
                        [
                            'invalid' => $this->context->i18n->__('Your password is not strong enough.'),
                            'min_length' => $this->context->i18n->__('Your password is not strong enough (too short).'),
                        ]
                    );
                } else {
                    $passwordValidator = new sfValidatorString(['required' => !isset($this->getRoute()->resource)]);
                }

                if (isset($this->getRoute()->resource)) {
                    $passwordValidator = new sfValidatorAnd([
                        $passwordValidator,
                        new sfValidatorCallback(['callback' => [$this, 'preventPasswordReuse']]),
                    ]);
                }

                $this->form->setValidator('password', $passwordValidator);
                $this->form->setWidget('password', new sfWidgetFormInputPassword());

                // no break
            case 'confirmPassword':
                $this->form->setDefault('confirmPassword', null);
                $this->form->setValidator('confirmPassword', new sfValidatorString());
                $this->form->setWidget('confirmPassword', new sfWidgetFormInputPassword());

                break;
        }
    }

    protected function processField($field)
    {
        switch ($name = $field->getName()) {
            case 'confirmPassword':
                break;

            case 'password':
                if (0 < strlen(trim($this->form->getValue('password')))) {
                    $this->resource->setPassword($this->form->getValue('password'));
                }

                break;
        }
    }
}
