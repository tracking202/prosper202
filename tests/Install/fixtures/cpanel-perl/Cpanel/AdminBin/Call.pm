package Cpanel::AdminBin::Call;
# Calls an admin module as cPanel does: only what _actions() lists, and an exception reaches the caller without its details.
use strict;
use warnings;

sub call {
    my ( $namespace, $module, $function, @args ) = @_;
    my $class = "Cpanel::Admin::Modules::${namespace}::$module";
    my $answer = eval {
        eval "require $class; 1" or die $@;
        grep { $_ eq $function } $class->_actions() or die "$function is not an action\n";
        $class->new()->$function(@args);
    };
    if ($@) {
        print {*STDERR} "admin error: $@";
        die "The administrative request failed (error 1a2b3c).\n";
    }
    return $answer;
}
1;
