module.exports = {
  extends: ['stylelint-config-standard'],
  rules: {
    'at-rule-empty-line-before': null,
    'custom-property-empty-line-before': null,
    'no-descending-specificity': null,
    'property-no-vendor-prefix': null,
    // Punkt trennt Unterschichten (cv.base); Teile sind kebab-case.
    'layer-name-pattern': [
      '^[a-z][a-z0-9]*(-[a-z0-9]+)*(\\.[a-z][a-z0-9]*(-[a-z0-9]+)*)*$',
      { message: (name) =>
          `Expected layer name "${name}" to be kebab-case parts ` +
          'joined by dots' }
    ]
  }
};
