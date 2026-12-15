define(
  ['jquery', 'Magento_Checkout/js/view/payment/default', 'mage/url', 'ko'],
  function ($, Component, url, ko){
    'use strict';

    return Component.extend({
      defaults: {
        template               : 'NetworkInternational_NGenius/payment/ngeniusonline',
        redirectAfterPlaceOrder: false,
        aftRecipientName       : '',
        aftPurposeOfPayment    : ''
      },

      initObservable: function () {
        this._super()
            .observe(['aftRecipientName', 'aftPurposeOfPayment']);
        return this;
      },

      getLogoSrc: function (){
        var config = window.checkoutConfig && window.checkoutConfig.payment && window.checkoutConfig.payment[this.getCode()];
        if (config && config.logoSrc) {
          return config.logoSrc;
        }
        return window.location.origin + '/pub/static/frontend/Magento/luma/en_US/NetworkInternational_NGenius/images/ngenius_logo.png';
      },

      isAftEnabled: function () {
        var config = window.checkoutConfig && window.checkoutConfig.payment && window.checkoutConfig.payment[this.getCode()];
        return !!(config && config.isAftEnabled);
      },

      getData: function () {
        var data = this._super();
        if (this.isAftEnabled()) {
          data.additional_data = data.additional_data || {};
          data.additional_data.aft_recipient_name      = this.aftRecipientName();
          data.additional_data.aft_purpose_of_payment  = this.aftPurposeOfPayment();
        }
        return data;
      },

      validate: function () {
        if (this.isAftEnabled()) {
          var name = $.trim(this.aftRecipientName());
          if (!name) {
            this.messageContainer.addErrorMessage({message: 'Recipient Full Name is required for this payment method.'});
            return false;
          }
        }
        return true;
      },

      afterPlaceOrder: function (){
        $('#ngenius_redirect_msg').show();
        window.location.replace(url.build('networkinternational/ngeniusonline/redirect'));
      }
    });
  });
